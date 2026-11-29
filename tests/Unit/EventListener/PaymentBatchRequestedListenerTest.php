<?php

/**
 * PaymentBatchRequestedListener unit tests
 *
 * The typed payment batch command (REQ-LPP-011) end to end through the real
 * event class, the real PaymentBatchService and the real LogPaymentProvider,
 * with only OpenRegister mocked: the result slot with one line per submitted
 * line, a refused line beside an accepted one, and every refusal code without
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
use OCA\Integriq\Service\Payment\LogPaymentProvider;
use OCA\Integriq\Service\Payment\MolliePaymentProvider;
use OCA\Integriq\Service\Payment\PaymentBatchService;
use OCA\Integriq\Service\Payment\PaymentBatchServiceInterface;
use OCA\Integriq\Service\Payment\PaymentProviderRegistry;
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

		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$log      = new LogPaymentProvider();
		$mollie   = $this->createMock(originalClassName: MolliePaymentProvider::class);
		$mollie->method('getProviderId')->willReturn('mollie');
		$registry = new PaymentProviderRegistry(providers: [$mollie, $log]);
		$this->listener = new PaymentBatchRequestedListener(
			batches: new PaymentBatchService(objectService: $this->objectService, providers: $registry, logProvider: $log, l: $l10n),
			logger: new NullLogger()
		);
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
		$first = [
			'lineRef' => 'L1',
			'amount' => ['value' => '1250', 'currency' => 'EUR'],
			'creditorName' => 'Stichting Buurthuis',
			'creditorIban' => 'NL91ABNA0417164300',
			'remittanceInformation' => 'Subsidie 2026',
		];
		$second = [
			'lineRef' => 'L2',
			'amount' => ['value' => '99.5', 'currency' => 'eur'],
			'creditorName' => 'Sportclub Oost',
			'creditorIban' => $secondIban,
		];

		return new PaymentBatchRequestedEvent(
			batch: [
				'batchRef' => 'run-2026-11-30',
				'debtorIban' => 'NL02ABNA0123456789',
				'executionDate' => '2026-12-01',
				'lines' => [$first, $second],
				'correlationId' => 'corr-1',
			],
			sourceApp: 'shillinq'
		);
	}//end command()

	/**
	 * A batch on the log sandbox: one accepted line per submitted line, a batch id, dormant.
	 *
	 * @return void
	 */
	public function testABatchOnTheLogSandboxIsAcceptedLineByLine(): void {
		$this->givenSource(provider: 'log');

		$event = $this->command();
		$this->listener->handle($event);

		$this->assertTrue(condition: $event->isHandled());
		$this->assertNull(actual: $event->getRefusal());
		$result = $event->getResult();
		$this->assertStringStartsWith(prefix: 'MOCK-BATCH-', string: $result['providerBatchId']);
		$this->assertSame(expected: 'log', actual: $result['provider']);
		$this->assertTrue(condition: $result['dormant']);
		$this->assertSame(expected: ['L1', 'L2'], actual: array_column($result['lines'], 'lineRef'));
		$this->assertSame(expected: ['accepted', 'accepted'], actual: array_column($result['lines'], 'status'));
		foreach ($result['lines'] as $line) {
			$this->assertStringStartsWith(prefix: 'MOCK-CT-', string: $line['providerPaymentId']);
			$this->assertSame(expected: '', actual: $line['reason']);
		}
	}//end testABatchOnTheLogSandboxIsAcceptedLineByLine()

	/**
	 * A line whose IBAN fails the check is refused with the reason; the other stays accepted.
	 *
	 * @return void
	 */
	public function testARefusedLineIsNamedAndTheRestStayAccepted(): void {
		$this->givenSource(provider: 'log');

		$event = $this->command(secondIban: 'NL91ABNA0417164301');
		$this->listener->handle($event);

		$this->assertNull(actual: $event->getRefusal(), message: 'A refused line never refuses the batch.');
		$lines = $event->getResult()['lines'];
		$this->assertSame(expected: 'accepted', actual: $lines[0]['status']);
		$this->assertSame(expected: 'refused', actual: $lines[1]['status']);
		$this->assertSame(expected: '', actual: $lines[1]['providerPaymentId']);
		$this->assertStringContainsString(needle: 'NL91ABNA0417164301', haystack: $lines[1]['reason']);
	}//end testARefusedLineIsNamedAndTheRestStayAccepted()

	/**
	 * Mollie has no outgoing transfers: the batch is refused as unsupported.
	 *
	 * @return void
	 */
	public function testABindingWithoutOutgoingTransfersRefusesTheBatch(): void {
		$this->givenSource(provider: 'mollie');

		$event = $this->command();
		$this->listener->handle($event);

		$this->assertTrue(condition: $event->isHandled());
		$this->assertNull(actual: $event->getResult());
		$this->assertSame(expected: 'unsupported', actual: $event->getRefusal()['code']);
		$this->assertStringContainsString(needle: 'mollie', haystack: $event->getRefusal()['reason']);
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

		$this->assertSame(expected: 'no-source', actual: $event->getRefusal()['code']);
	}//end testNoSourceIsRefusedWithoutAnException()

	/**
	 * A batch without lines is refused `invalid` before any source is read.
	 *
	 * @return void
	 */
	public function testAnEmptyBatchIsRefusedAsInvalid(): void {
		$this->objectService->expects($this->never())->method('findAll');

		$event = new PaymentBatchRequestedEvent(
			batch: ['batchRef' => 'run-1', 'debtorIban' => 'NL02ABNA0123456789', 'executionDate' => '2026-12-01', 'lines' => []],
			sourceApp: 'shillinq'
		);
		$this->listener->handle($event);

		$this->assertSame(expected: 'invalid', actual: $event->getRefusal()['code']);
	}//end testAnEmptyBatchIsRefusedAsInvalid()

	/**
	 * A provider failure is refused `provider-error`; an answered command is not
	 * answered twice; the source slug reaches the service.
	 *
	 * @return void
	 */
	public function testAProviderFailureIsRefusedAndAHandledCommandIsLeftAlone(): void {
		$batches = $this->createMock(originalClassName: PaymentBatchServiceInterface::class);
		$batches->expects($this->once())->method('submitBatch')
			->with($this->callback(callback: fn (array $payload): bool => $payload['sourceSlug'] === 'bank-live'))
			->willThrowException(new PaymentProviderException(message: 'bank down'));
		$listener = new PaymentBatchRequestedListener(batches: $batches, logger: new NullLogger());

		$event = new PaymentBatchRequestedEvent(batch: ['batchRef' => 'run-1', 'sourceSlug' => 'bank-live'], sourceApp: 'shillinq');
		$listener->handle($event);
		$listener->handle($event);
		$listener->handle(new Event());

		$this->assertSame(expected: ['code' => 'provider-error', 'reason' => 'bank down'], actual: $event->getRefusal());
	}//end testAProviderFailureIsRefusedAndAHandledCommandIsLeftAlone()
}//end class
