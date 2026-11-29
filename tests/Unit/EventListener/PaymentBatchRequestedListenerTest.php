<?php

/**
 * PaymentBatchRequestedListener unit tests
 *
 * The typed payment batch command (REQ-LPP-011) end to end through the real
 * event class, the real PaymentIntentService and the real LogPaymentProvider,
 * with only OpenRegister mocked: the result slot with one line per submitted
 * line, a refused line beside accepted ones, and every refusal code without
 * an exception reaching the caller.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\Event\PaymentBatchRequestedEvent;
use OCA\Integriq\EventListener\PaymentBatchRequestedListener;
use OCA\Integriq\Exception\PaymentProviderException;
use OCA\Integriq\Service\EventService;
use OCA\Integriq\Service\Payment\LogPaymentProvider;
use OCA\Integriq\Service\Payment\MolliePaymentProvider;
use OCA\Integriq\Service\PaymentIntentService;
use OCA\Integriq\Service\PaymentIntentServiceInterface;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\EventDispatcher\Event;
use OCP\IL10N;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * Tests for the payment batch command listener.
 */
class PaymentBatchRequestedListenerTest extends TestCase {

	/**
	 * The OpenRegister object service mock.
	 *
	 * @var \PHPUnit\Framework\MockObject\MockObject
	 */
	private $objectService;

	/**
	 * The Mollie binding mock.
	 *
	 * @var MolliePaymentProvider&\PHPUnit\Framework\MockObject\MockObject
	 */
	private $mollie;

	/**
	 * The subject.
	 *
	 * @var PaymentBatchRequestedListener
	 */
	private PaymentBatchRequestedListener $listener;

	/**
	 * {@inheritDoc}
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->objectService = ObjectServiceMockBuilder::make($this);
		$this->objectService->expects($this->never())->method('saveObject');
		$this->mollie = $this->createMock(MolliePaymentProvider::class);

		$l = $this->createMock(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		$service = new PaymentIntentService(
			$this->objectService,
			new LogPaymentProvider(),
			$this->mollie,
			$this->createMock(EventService::class),
			$l,
			new NullLogger()
		);
		$this->listener = new PaymentBatchRequestedListener(payments: $service, logger: new NullLogger());
	}//end setUp()

	/**
	 * A configured payment source on the given provider.
	 *
	 * @param string $provider The provider.
	 *
	 * @return void
	 */
	private function givenSource(string $provider): void {
		$source = new ObjectEntity();
		$source->setObject(['slug' => $provider . '-live', 'type' => 'payment', 'configuration' => ['provider' => $provider]]);
		$this->objectService->method('findAll')->willReturn(['results' => [$source], 'total' => 1]);
	}//end givenSource()

	/**
	 * A run of two subsidy payments; the second creditor IBAN as given.
	 *
	 * @param string $secondIban The second line's IBAN.
	 *
	 * @return PaymentBatchRequestedEvent
	 */
	private function command(string $secondIban='DE89 3704 0044 0532 0130 00'): PaymentBatchRequestedEvent {
		return new PaymentBatchRequestedEvent(
			sourceApp: 'shillinq',
			batchRef: 'run-2026-11-30',
			debtorIban: 'NL02ABNA0123456789',
			executionDate: '2026-12-01',
			lines: [
				['lineRef' => 'L1', 'amount' => ['value' => '1250', 'currency' => 'EUR'], 'creditorName' => 'Stichting Buurthuis', 'creditorIban' => 'NL91ABNA0417164300', 'remittanceInformation' => 'Subsidie 2026'],
				['lineRef' => 'L2', 'amount' => ['value' => '99.5', 'currency' => 'eur'], 'creditorName' => 'Sportclub Oost', 'creditorIban' => $secondIban],
			],
			correlationId: 'corr-1'
		);
	}//end command()

	/**
	 * A batch on the log sandbox: one accepted line per submitted line, a batch id, dormant.
	 *
	 * @return void
	 */
	public function testABatchOnTheLogSandboxIsAcceptedLineByLine(): void {
		$this->givenSource('log');

		$event = $this->command();
		$this->listener->handle($event);

		$this->assertTrue($event->isHandled());
		$this->assertNull($event->getRefusal());
		$result = $event->getResult();
		$this->assertStringStartsWith('MOCK-BATCH-', $result['providerBatchId']);
		$this->assertSame('log', $result['provider']);
		$this->assertTrue($result['dormant']);
		$this->assertSame(['L1', 'L2'], array_column($result['lines'], 'lineRef'));
		$this->assertSame(['accepted', 'accepted'], array_column($result['lines'], 'status'));
		foreach ($result['lines'] as $line) {
			$this->assertStringStartsWith('MOCK-CT-', $line['providerPaymentId']);
			$this->assertSame('', $line['reason']);
		}
	}//end testABatchOnTheLogSandboxIsAcceptedLineByLine()

	/**
	 * A line whose IBAN fails the check is refused with the reason; the other stays accepted.
	 *
	 * @return void
	 */
	public function testARefusedLineIsNamedAndTheRestStayAccepted(): void {
		$this->givenSource('log');

		$event = $this->command(secondIban: 'NL91ABNA0417164301');
		$this->listener->handle($event);

		$this->assertNull($event->getRefusal(), 'A refused line never refuses the batch.');
		$lines = $event->getResult()['lines'];
		$this->assertSame('accepted', $lines[0]['status']);
		$this->assertSame('refused', $lines[1]['status']);
		$this->assertSame('', $lines[1]['providerPaymentId']);
		$this->assertStringContainsString('NL91ABNA0417164301', $lines[1]['reason']);
	}//end testARefusedLineIsNamedAndTheRestStayAccepted()

	/**
	 * Mollie has no outgoing transfers: the batch is refused as unsupported.
	 *
	 * @return void
	 */
	public function testABindingWithoutOutgoingTransfersRefusesTheBatch(): void {
		$this->givenSource('mollie');

		$event = $this->command();
		$this->listener->handle($event);

		$this->assertTrue($event->isHandled());
		$this->assertNull($event->getResult());
		$this->assertSame('unsupported', $event->getRefusal()['code']);
		$this->assertStringContainsString('mollie', $event->getRefusal()['reason']);
	}//end testABindingWithoutOutgoingTransfersRefusesTheBatch()

	/**
	 * No payment source: refused `no-source`, nothing thrown.
	 *
	 * @return void
	 */
	public function testNoSourceIsRefusedWithoutAnException(): void {
		$this->objectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);

		$event = $this->command();
		$this->listener->handle($event);

		$this->assertSame('no-source', $event->getRefusal()['code']);
	}//end testNoSourceIsRefusedWithoutAnException()

	/**
	 * A batch without lines is refused `invalid` before any source is read.
	 *
	 * @return void
	 */
	public function testAnEmptyBatchIsRefusedAsInvalid(): void {
		$this->objectService->expects($this->never())->method('findAll');

		$event = new PaymentBatchRequestedEvent(sourceApp: 'shillinq', batchRef: 'run-1', debtorIban: 'NL02ABNA0123456789', executionDate: '2026-12-01', lines: []);
		$this->listener->handle($event);

		$this->assertSame('invalid', $event->getRefusal()['code']);
	}//end testAnEmptyBatchIsRefusedAsInvalid()

	/**
	 * A provider failure is refused `provider-error`; an answered command is not answered twice.
	 *
	 * @return void
	 */
	public function testAProviderFailureIsRefusedAndAHandledCommandIsLeftAlone(): void {
		$payments = $this->createMock(PaymentIntentServiceInterface::class);
		$payments->expects($this->once())->method('submitBatch')->willThrowException(new PaymentProviderException('bank down'));
		$listener = new PaymentBatchRequestedListener(payments: $payments, logger: new NullLogger());

		$event = $this->command();
		$listener->handle($event);
		$listener->handle($event);
		$listener->handle(new Event());

		$this->assertSame(['code' => 'provider-error', 'reason' => 'bank down'], $event->getRefusal());
	}//end testAProviderFailureIsRefusedAndAHandledCommandIsLeftAlone()
}//end class
