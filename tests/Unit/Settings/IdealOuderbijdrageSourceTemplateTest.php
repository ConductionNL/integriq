<?php

/**
 * Contract tests for the seeded iDEAL ouderbijdrage payment-source template.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/psp-source-template/spec.md#requirement-the-seeded-configuration-produces-a-working-mock-ideal-payment-req-002
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use OCA\Integriq\Service\Payment\LogPaymentProvider;
use PHPUnit\Framework\TestCase;

/**
 * Proves the `ideal-ouderbijdrage` connector template is genuinely
 * wired to the existing payment stack — not a decorative JSON file. Loads
 * the template's source as `CatalogRegistryService::findSeedSourcePayload()`
 * would, then exercises its `configuration` object against the real,
 * unmodified `LogPaymentProvider`.
 */
class IdealOuderbijdrageSourceTemplateTest extends TestCase {
	/**
	 * Path to the template under test (connector-templates-not-sources).
	 *
	 * @var string
	 */
	private const TEMPLATE_PATH = __DIR__ . '/../../../lib/Settings/connector-templates/payments/ideal-ouderbijdrage.json';

	/**
	 * The template's source with the template slug as its `@self`, as Instantiate creates it.
	 *
	 * @return array<string,mixed>
	 */
	private function loadSeededObject(): array {
		$raw = file_get_contents(filename: self::TEMPLATE_PATH);
		$this->assertIsString(actual: $raw);

		$decoded = json_decode(json: $raw, associative: true);
		$this->assertIsArray(actual: $decoded);
		$this->assertIsArray(actual: $decoded['source']);

		return ['@self' => ['register' => 'integriq', 'schema' => 'source', 'slug' => $decoded['x-template']['slug']]] + $decoded['source'];
	}//end loadSeededObject()

	/**
	 * @return void
	 */
	public function testFragmentIsValidJsonWithASourceSelfBlock(): void {
		$object = $this->loadSeededObject();

		$this->assertSame('source', $object['@self']['schema']);
		$this->assertSame('ideal-ouderbijdrage', $object['@self']['slug']);
		$this->assertSame('payment', $object['type']);
	}//end testFragmentIsValidJsonWithASourceSelfBlock()

	/**
	 * @return void
	 */
	public function testFragmentIsDormantByDefault(): void {
		$object = $this->loadSeededObject();

		$this->assertFalse($object['isEnabled']);
		$this->assertSame('log', $object['configuration']['provider']);
	}//end testFragmentIsDormantByDefault()

	/**
	 * The register no longer seeds it; the template library ships it instead.
	 *
	 * @return void
	 */
	public function testTheRegisterNoLongerSeedsIt(): void {
		$this->assertFileDoesNotExist(filename: __DIR__ . '/../../../lib/Settings/register.d/ideal-ouderbijdrage-source.json');
		foreach (glob(pattern: __DIR__ . '/../../../lib/Settings/register.d/*.json') as $fragment) {
			$this->assertStringNotContainsString(
				needle: '"ideal-ouderbijdrage"',
				haystack: (string)file_get_contents(filename: $fragment),
				message: basename(path: $fragment)
			);
		}
	}//end testTheRegisterNoLongerSeedsIt()

	/**
	 * @return void
	 *
	 * @spec openspec/specs/psp-source-template/spec.md#scenario-the-seeded-configuration-works-against-the-existing-mock-provider
	 */
	public function testSeededConfigurationProducesAWorkingIdealMockPayment(): void {
		$object = $this->loadSeededObject();
		$configuration = $object['configuration'];

		$provider = new LogPaymentProvider();
		$result = $provider->createPayment(
			sourceConfiguration: $configuration,
			payload: [
				'amount' => ['value' => '25.00', 'currency' => 'EUR'],
				'description' => 'Schoolreisje groep 6',
			]
		);

		$this->assertSame('ideal', $result['extras']['method']);
		$this->assertSame('open', $result['paymentStatus']);
		$this->assertStringStartsWith('MOCK-PAY-', $result['providerPaymentId']);
		$this->assertStringStartsWith('https://sandbox.payment.example/checkout/', $result['checkoutUrl']);
	}//end testSeededConfigurationProducesAWorkingIdealMockPayment()

	/**
	 * @return void
	 */
	public function testSeededConfigurationRoundTripsThroughFetchPaymentStatus(): void {
		$object = $this->loadSeededObject();
		$configuration = $object['configuration'];

		$provider = new LogPaymentProvider();
		$created = $provider->createPayment(
			sourceConfiguration: $configuration,
			payload: ['amount' => ['value' => '10.00', 'currency' => 'EUR'], 'description' => 'Overblijfkosten']
		);

		$status = $provider->fetchPaymentStatus(
			sourceConfiguration: $configuration,
			providerPaymentId: $created['providerPaymentId']
		);

		// No status seeded in configuration.mockStatuses -> default 'open'.
		$this->assertSame('open', $status['paymentStatus']);
		$this->assertSame($created['providerPaymentId'], $status['providerPaymentId']);
	}//end testSeededConfigurationRoundTripsThroughFetchPaymentStatus()
}//end class
