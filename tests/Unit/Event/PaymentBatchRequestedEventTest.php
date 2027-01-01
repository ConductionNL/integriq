<?php
/**
 * The payment batch command: what a sibling app asks for and how integriq answers it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/live-payment-providers/spec.md#requirement-a-sibling-app-submits-a-payment-batch-through-a-typed-command-req-lpp-011
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Event;

use OCA\Integriq\Event\PaymentBatchRequestedEvent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The batch envelope, the requesting app and the answer slot.
 */
#[CoversClass(\OCA\Integriq\Event\PaymentBatchRequestedEvent::class)]
class PaymentBatchRequestedEventTest extends TestCase {

	/**
	 * A batch envelope for one credit transfer.
	 *
	 * @return array<string, mixed>
	 */
	private function batch(): array {
		return [
			'batchRef'      => 'run-2026-12',
			'debtorIban'    => 'NL91ABNA0417164300',
			'executionDate' => '2026-12-31',
			'lines'         => [
				[
					'lineRef'      => 'L1',
					'amount'       => ['value' => '12.50', 'currency' => 'EUR'],
					'creditorName' => 'Supplier BV',
					'creditorIban' => 'NL02ABNA0123456789',
				],
			],
		];
	}//end batch()

	/**
	 * The envelope and the requester come back exactly as the caller sent them.
	 *
	 * @return void
	 */
	public function testTheEnvelopeAndRequesterAreReturnedAsSent(): void {
		$event = new PaymentBatchRequestedEvent(batch: $this->batch(), sourceApp: 'shillinq');

		$this->assertSame(expected: $this->batch(), actual: $event->getBatch());
		$this->assertSame(expected: 'shillinq', actual: $event->getRequester());
	}//end testTheEnvelopeAndRequesterAreReturnedAsSent()

	/**
	 * Before anyone answers, the command is unhandled with no result and no refusal.
	 *
	 * @return void
	 */
	public function testAnUnansweredCommandIsUnhandled(): void {
		$event = new PaymentBatchRequestedEvent(batch: $this->batch(), sourceApp: 'shillinq');

		$this->assertFalse(condition: $event->isHandled());
		$this->assertNull(actual: $event->getResult());
		$this->assertNull(actual: $event->getRefusal());
	}//end testAnUnansweredCommandIsUnhandled()

	/**
	 * An answer marks the command handled and hands the submission back to the caller.
	 *
	 * @return void
	 */
	public function testAnAnswerCarriesTheSubmissionToTheCaller(): void {
		$event      = new PaymentBatchRequestedEvent(batch: $this->batch(), sourceApp: 'shillinq');
		$submission = [
			'providerBatchId' => 'PB-1',
			'provider'        => 'mollie',
			'dormant'         => false,
			'lines'           => [['lineRef' => 'L1', 'providerPaymentId' => 'P-1', 'status' => 'accepted', 'reason' => '']],
		];

		$event->setResult($submission);

		$this->assertTrue(condition: $event->isHandled());
		$this->assertSame(expected: $submission, actual: $event->getResult());
		$this->assertNull(actual: $event->getRefusal());
	}//end testAnAnswerCarriesTheSubmissionToTheCaller()

	/**
	 * A refusal carries a code and a reason, leaves no result and never throws.
	 *
	 * @return void
	 */
	public function testARefusalCarriesCodeAndReasonWithoutAResult(): void {
		$event = new PaymentBatchRequestedEvent(batch: $this->batch(), sourceApp: 'shillinq');

		$event->refuse('no-source', 'No payment source is enabled');

		$this->assertTrue(condition: $event->isHandled());
		$this->assertNull(actual: $event->getResult());
		$this->assertSame(
			expected: ['code' => 'no-source', 'reason' => 'No payment source is enabled'],
			actual: $event->getRefusal()
		);
	}//end testARefusalCarriesCodeAndReasonWithoutAResult()

	/**
	 * A later answer replaces an earlier refusal, so the caller sees one outcome.
	 *
	 * @return void
	 */
	public function testALaterAnswerReplacesAnEarlierRefusal(): void {
		$event = new PaymentBatchRequestedEvent(batch: $this->batch(), sourceApp: 'shillinq');

		$event->refuse('provider-error', 'Timeout');
		$event->setResult(['providerBatchId' => 'PB-2']);

		$this->assertNull(actual: $event->getRefusal());
		$this->assertSame(expected: ['providerBatchId' => 'PB-2'], actual: $event->getResult());
	}//end testALaterAnswerReplacesAnEarlierRefusal()
}//end class
