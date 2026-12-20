<?php

/**
 * Unit tests for SandboxPaymentSettler.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Payment
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-29-payment-sandbox-checkout/tasks.md#task-2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Payment;

use OCA\Integriq\Service\EventService;
use OCA\Integriq\Service\Payment\LogPaymentProvider;
use OCA\Integriq\Service\Payment\MolliePaymentProvider;
use OCA\Integriq\Service\Payment\SandboxPaymentSettler;
use OCA\Integriq\Service\PaymentIntentService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * A log-provider payment is settled on the sandbox checkout (REQ-LPP-010).
 *
 * @spec openspec/changes/archive/2026-11-29-payment-sandbox-checkout/specs/live-payment-providers/spec.md#requirement-a-log-provider-payment-is-settled-on-the-sandbox-checkout-req-lpp-010
 */
class SandboxPaymentSettlerTest extends TestCase {

	/**
	 * A provider payment id of the form the log provider issues.
	 *
	 * @var string
	 */
	private const ID = 'MOCK-PAY-3-0123456789abcdef';

	/**
	 * @var \OCA\OpenRegister\Service\ObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * @var LogPaymentProvider|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $logProvider;

	/**
	 * @var EventService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $eventService;

	/**
	 * @var SandboxPaymentSettler
	 */
	private SandboxPaymentSettler $settler;

	/**
	 * Set up test fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->objectService = ObjectServiceMockBuilder::make($this);
		$this->logProvider = $this->createMock(LogPaymentProvider::class);
		$this->eventService = $this->createMock(EventService::class);
		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		$payments = new PaymentIntentService(
			objectService: $this->objectService,
			logProvider: $this->logProvider,
			mollieProvider: $this->createMock(originalClassName: MolliePaymentProvider::class),
			eventService: $this->eventService,
			l: $l,
			logger: $this->createMock(originalClassName: LoggerInterface::class)
		);
		$this->settler = new SandboxPaymentSettler(payments: $payments);

	}//end setUp()

	/**
	 * A payment intent record.
	 *
	 * @param array<string, mixed> $data The object data.
	 *
	 * @return ObjectEntity
	 */
	private function intent(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject(
			array_merge(
				[
					'sourceSlug' => 'payment-sandbox',
					'provider' => 'log',
					'providerPaymentId' => self::ID,
					'paymentStatus' => 'open',
					'lastOutcome' => null,
					'redirectUrl' => 'https://portal.example/done',
				],
				$data
			)
		);
		$entity->setUuid('pi-sandbox-1');
		return $entity;

	}//end intent()

	/**
	 * Opening the checkout stores the payment paid, emits one captured event
	 * and gives the return address, without asking the provider.
	 *
	 * @spec openspec/specs/live-payment-providers/spec.md#scenario-the-payer-returns-from-the-sandbox-checkout-as-paid
	 *
	 * @return void
	 */
	public function testAnOpenLogPaymentIsSettledAsPaid(): void {
		$record = $this->intent(data: []);
		$this->objectService->method('findAll')->willReturn(['results' => [$record], 'total' => 1]);
		$this->logProvider->expects($this->never())->method('fetchPaymentStatus');

		$this->objectService->expects($this->once())
			->method('saveObject')
			->with($this->callback(static fn (array $object): bool => $object['paymentStatus'] === 'paid' && $object['lastOutcome'] === 'captured'))
			->willReturn($record);
		$this->eventService->expects($this->once())
			->method('emitCloudEvent')
			->with(
				PaymentIntentService::EVENT_TYPE_STATUS,
				'/payments/' . self::ID,
				self::ID,
				$this->callback(static fn (array $data): bool => $data['outcome'] === 'captured')
			);

		$result = $this->settler->settle(providerPaymentId: self::ID);

		$this->assertSame(['result' => 'applied', 'redirectUrl' => 'https://portal.example/done'], $result);

	}//end testAnOpenLogPaymentIsSettledAsPaid()

	/**
	 * An intent created on a source without a slug reads `sourceSlug` back as
	 * null; it is sent back as '', so OpenRegister does not refuse the save of
	 * this required string (found live 29 Nov).
	 *
	 * @return void
	 */
	public function testANullSourceSlugIsSentBackEmpty(): void {
		$record = $this->intent(data: ['sourceSlug' => null]);
		$this->objectService->method('findAll')->willReturn(['results' => [$record], 'total' => 1]);
		$this->objectService->expects($this->once())
			->method('saveObject')
			->with($this->callback(static fn (array $object): bool => $object['sourceSlug'] === '' && $object['paymentStatus'] === 'paid'))
			->willReturn($record);

		$this->assertSame('applied', $this->settler->settle(providerPaymentId: self::ID)['result']);

	}//end testANullSourceSlugIsSentBackEmpty()

	/**
	 * A second visit emits nothing: the lastOutcome guard of the webhook path applies.
	 *
	 * @spec openspec/specs/live-payment-providers/spec.md#scenario-a-second-visit-changes-nothing
	 *
	 * @return void
	 */
	public function testASecondVisitEmitsNoSecondEvent(): void {
		$record = $this->intent(data: ['paymentStatus' => 'paid', 'lastOutcome' => 'captured']);
		$this->objectService->method('findAll')->willReturn(['results' => [$record], 'total' => 1]);
		$this->objectService->method('saveObject')->willReturn($record);
		$this->eventService->expects($this->never())->method('emitCloudEvent');

		$result = $this->settler->settle(providerPaymentId: self::ID);

		$this->assertSame('noop', $result['result']);
		$this->assertSame('https://portal.example/done', $result['redirectUrl']);

	}//end testASecondVisitEmitsNoSecondEvent()

	/**
	 * A payment on a live provider is never settled by the sandbox checkout.
	 *
	 * @return void
	 */
	public function testALivePaymentIsNeverSettled(): void {
		$this->objectService->method('findAll')->willReturn(['results' => [$this->intent(data: ['provider' => 'mollie'])], 'total' => 1]);
		$this->objectService->expects($this->never())->method('saveObject');
		$this->eventService->expects($this->never())->method('emitCloudEvent');

		$this->assertNull($this->settler->settle(providerPaymentId: self::ID));

	}//end testALivePaymentIsNeverSettled()

	/**
	 * An unknown id, or an id of the old guessable counter form, settles nothing.
	 *
	 * @return void
	 */
	public function testAnUnknownOrGuessableIdSettlesNothing(): void {
		$this->objectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);
		$this->objectService->expects($this->never())->method('saveObject');

		$this->assertNull($this->settler->settle(providerPaymentId: self::ID));
		$this->assertNull($this->settler->settle(providerPaymentId: 'MOCK-PAY-1'));
		$this->assertNull($this->settler->settle(providerPaymentId: ''));

	}//end testAnUnknownOrGuessableIdSettlesNothing()
}//end class
