<?php

/**
 * Unit tests for LogPaymentProvider.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Payment
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-07-13-live-payment-providers/tasks.md#task-2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Payment;

use OCA\Integriq\Service\Payment\LogPaymentProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests for the sandbox/mock payment provider.
 *
 * @spec openspec/changes/archive/2026-07-13-live-payment-providers/specs/live-payment-providers/spec.md#requirement-payment-provider-abstraction-with-log-and-mollie-bindings-req-lpp-002
 */
class LogPaymentProviderTest extends TestCase {

	/**
	 * @var LogPaymentProvider
	 */
	private LogPaymentProvider $provider;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->provider = new LogPaymentProvider();

	}//end setUp()

	/**
	 * createPayment returns a synthetic MOCK-PAY-<n> id and a checkout URL with no network call.
	 *
	 * @return void
	 */
	public function testCreatePaymentReturnsIncrementingMockIdAndCheckoutUrl(): void {
		$payload = [
			'amount' => ['value' => '10.00', 'currency' => 'EUR'],
			'description' => 'Invoice INV-1',
			'redirectUrl' => 'https://example.com/return',
			'webhookUrl' => 'https://example.com/webhook',
			'method' => 'ideal',
		];

		$first = $this->provider->createPayment(sourceConfiguration: [], payload: $payload);
		$second = $this->provider->createPayment(sourceConfiguration: [], payload: $payload);

		$this->assertMatchesRegularExpression('/^MOCK-PAY-\d+-[0-9a-f]{16}$/', $first['providerPaymentId']);
		$this->assertNotSame($first['providerPaymentId'], $second['providerPaymentId']);
		$this->assertSame('open', $first['paymentStatus']);
		$this->assertStringContainsString($first['providerPaymentId'], $first['checkoutUrl']);
		$this->assertSame('ideal', $first['extras']['method']);

	}//end testCreatePaymentReturnsIncrementingMockIdAndCheckoutUrl()

	/**
	 * createPayment defaults method to "ideal" when the payload omits it.
	 *
	 * @return void
	 */
	public function testCreatePaymentDefaultsMethodToIdeal(): void {
		$result = $this->provider->createPayment(
			sourceConfiguration: [],
			payload: [
				'amount' => ['value' => '5.00', 'currency' => 'EUR'],
				'description' => 'Invoice INV-2',
				'redirectUrl' => 'https://example.com/return',
				'webhookUrl' => 'https://example.com/webhook',
			]
		);

		$this->assertSame('ideal', $result['extras']['method']);

	}//end testCreatePaymentDefaultsMethodToIdeal()

	/**
	 * fetchPaymentStatus returns the seeded status from configuration.mockStatuses with no upstream call.
	 *
	 * @return void
	 */
	public function testFetchPaymentStatusReturnsSeededStatus(): void {
		$result = $this->provider->fetchPaymentStatus(
			sourceConfiguration: ['mockStatuses' => ['MOCK-PAY-1' => 'paid']],
			providerPaymentId: 'MOCK-PAY-1'
		);

		$this->assertSame('MOCK-PAY-1', $result['providerPaymentId']);
		$this->assertSame('paid', $result['paymentStatus']);

	}//end testFetchPaymentStatusReturnsSeededStatus()

	/**
	 * A mockStatuses value that is not a map is ignored: the status defaults to "open".
	 *
	 * @return void
	 */
	public function testFetchPaymentStatusIgnoresAMalformedSeed(): void {
		$result = $this->provider->fetchPaymentStatus(sourceConfiguration: ['mockStatuses' => 'paid'], providerPaymentId: 'MOCK-PAY-1');

		$this->assertSame(['providerPaymentId' => 'MOCK-PAY-1', 'paymentStatus' => 'open'], $result);
	}//end testFetchPaymentStatusIgnoresAMalformedSeed()

	/**
	 * fetchPaymentStatus defaults to "open" when no mock status is seeded for the id.
	 *
	 * @return void
	 */
	public function testFetchPaymentStatusDefaultsToOpenWhenUnseeded(): void {
		$result = $this->provider->fetchPaymentStatus(sourceConfiguration: [], providerPaymentId: 'MOCK-PAY-99');

		$this->assertSame('open', $result['paymentStatus']);

	}//end testFetchPaymentStatusDefaultsToOpenWhenUnseeded()
	/**
	 * The sandbox has no point of sale, no settlements and no terminals
	 * (REQ-LPP-008, REQ-LPP-009).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/messaging-payment-command-settlements-and-point-of-sale/specs/live-payment-providers/spec.md#requirement-a-payment-can-be-taken-on-a-registered-point-of-sale-device-req-lpp-009
	 */
	public function testTheSandboxHasNoPointOfSaleSettlementsOrTerminals(): void {
		$provider = new LogPaymentProvider();
		$this->assertSame([], $provider->fetchSettlements(['provider' => 'log'], '2026-09-01T00:00:00Z'));
		$this->assertSame([], $provider->listTerminals(['provider' => 'log']));

		$this->expectException(\OCA\Integriq\Exception\PaymentMethodUnsupportedException::class);
		$provider->createPayment(['provider' => 'log'], ['amount' => ['value' => '23.50', 'currency' => 'EUR'], 'description' => 'Kassa', 'method' => 'pointofsale', 'terminalId' => 'term_1']);
	}//end testTheSandboxHasNoPointOfSaleSettlementsOrTerminals()

	/**
	 * With a URL generator the checkout is integriq's own sandbox checkout route,
	 * and the id matches the form the sandbox checkout settles (REQ-LPP-010).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-29-payment-sandbox-checkout/tasks.md#task-1
	 */
	public function testTheCheckoutIsIntegriqsSandboxRoute(): void {
		$urlGenerator = $this->createMock(\OCP\IURLGenerator::class);
		$urlGenerator->expects($this->once())
			->method('linkToRouteAbsolute')
			->with(LogPaymentProvider::CHECKOUT_ROUTE, $this->callback(static fn (array $params): bool => str_starts_with($params['id'], 'MOCK-PAY-')))
			->willReturnCallback(
				static fn (string $route, array $params): string => 'https://nc.example/index.php/apps/integriq/sandbox/checkout/' . $params['id']
			);

		$result = (new LogPaymentProvider(urlGenerator: $urlGenerator))->createPayment(
			sourceConfiguration: [],
			payload: ['amount' => ['value' => '25.00', 'currency' => 'EUR'], 'description' => 'Leges']
		);

		$this->assertSame('https://nc.example/index.php/apps/integriq/sandbox/checkout/' . $result['providerPaymentId'], $result['checkoutUrl']);
		$this->assertMatchesRegularExpression(\OCA\Integriq\Service\Payment\SandboxPaymentSettler::ID_PATTERN, $result['providerPaymentId']);

	}//end testTheCheckoutIsIntegriqsSandboxRoute()

}//end class
