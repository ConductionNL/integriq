<?php

/**
 * Integriq PaymentBatchRequestedEvent
 *
 * The typed ADR-041 command a sibling app dispatches to have integriq submit
 * a batch of outgoing credit transfers (an approved payment run) through the
 * payment source's binding, without a Nextcloud session. The batch envelope
 * holds `batchRef`, `debtorIban`, `executionDate` (Y-m-d), `lines[]` of
 * `{lineRef, amount{value, currency}, creditorName, creditorIban,
 * creditorBic?, remittanceInformation?, endToEndId?}`, and optionally
 * `sourceSlug` (the payment source; the enabled one when absent) and
 * `correlationId`.
 *
 * Integriq's PaymentBatchRequestedListener answers it with the provider's
 * batch id and one result per line, or refuses it with a code (`invalid`,
 * `no-source`, `provider-error`, `unsupported`) and a reason; the caller never
 * sees an exception. A caller guards the dispatch with `class_exists()` so it
 * loads without integriq.
 *
 * @category Event
 * @package  OCA\Integriq\Event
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

namespace OCA\Integriq\Event;

use OCP\EventDispatcher\Event;

/**
 * Command: submit a payment batch for a sibling app, answered in the result slot.
 *
 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
 */
class PaymentBatchRequestedEvent extends Event {
	use CommandAnswer;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $batch     The batch envelope (see the class comment).
	 * @param string               $sourceApp The requesting app id, such as `shillinq`.
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function __construct(
		private readonly array $batch,
		private readonly string $sourceApp,
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The batch envelope as the caller sent it.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function getBatch(): array {
		return $this->batch;
	}//end getBatch()

	/**
	 * Which app asked for the batch.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function getRequester(): string {
		return $this->sourceApp;
	}//end getRequester()

	/**
	 * Answer with the submitted batch: `providerBatchId`, `provider`, `dormant`
	 * and `lines[]` of `{lineRef, providerPaymentId, status, reason}`.
	 *
	 * @param array<string, mixed> $result The submission.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function setResult(array $result): void {
		$this->answer(result: $result);
	}//end setResult()
}//end class
