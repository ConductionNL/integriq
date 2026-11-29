<?php

/**
 * Integriq PaymentBatchRequestedEvent
 *
 * The typed ADR-041 command a sibling app dispatches to have integriq submit
 * a batch of outgoing credit transfers (an approved payment run) through the
 * payment source's binding, without a Nextcloud session. It carries the
 * provenance (source app, batch reference, correlation id), the debtor
 * account, the execution date, the lines and optionally a payment source slug.
 * Integriq's PaymentBatchRequestedListener writes the provider's batch id and
 * one result per line into the result slot, or marks it handled with a
 * refusal code (`invalid`, `no-source`, `provider-error`, `unsupported`) and a
 * reason; the caller never sees an exception. A caller guards the dispatch
 * with `class_exists()` so it loads without integriq.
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

	/**
	 * The refusal codes the listener answers with.
	 *
	 * @var array<int, string>
	 */
	public const REFUSAL_CODES = ['invalid', 'no-source', 'provider-error', 'unsupported'];

	/**
	 * Whether a listener answered the command.
	 *
	 * @var boolean
	 */
	private bool $handled = false;

	/**
	 * The result, once the batch was submitted.
	 *
	 * @var array{providerBatchId: string, provider: string, dormant: bool, lines: list<array{lineRef: string, providerPaymentId: string, status: string, reason: string}>}|null
	 */
	private ?array $result = null;

	/**
	 * The refusal, when the command could not be served.
	 *
	 * @var array{code: string, reason: string}|null
	 */
	private ?array $refusal = null;

	/**
	 * Constructor.
	 *
	 * @param string                           $sourceApp     The requesting app id, such as `shillinq`.
	 * @param string                           $batchRef      The caller's reference for the batch, such as a payment run id.
	 * @param string                           $debtorIban    The account the transfers are paid from.
	 * @param string                           $executionDate The requested execution date, Y-m-d.
	 * @param list<array<string, mixed>>       $lines         `{lineRef, amount{value, currency}, creditorName, creditorIban, creditorBic?, remittanceInformation?, endToEndId?}`.
	 * @param string|null                      $sourceSlug    The payment source; null for the enabled one.
	 * @param string                           $correlationId The caller's correlation id.
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function __construct(
		private readonly string $sourceApp,
		private readonly string $batchRef,
		private readonly string $debtorIban,
		private readonly string $executionDate,
		private readonly array $lines,
		private readonly ?string $sourceSlug=null,
		private readonly string $correlationId='',
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The requesting app id.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function getSourceApp(): string {
		return $this->sourceApp;
	}//end getSourceApp()

	/**
	 * The caller's batch reference.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function getBatchRef(): string {
		return $this->batchRef;
	}//end getBatchRef()

	/**
	 * The debtor account.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function getDebtorIban(): string {
		return $this->debtorIban;
	}//end getDebtorIban()

	/**
	 * The requested execution date.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function getExecutionDate(): string {
		return $this->executionDate;
	}//end getExecutionDate()

	/**
	 * The lines as the caller sent them.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function getLines(): array {
		return $this->lines;
	}//end getLines()

	/**
	 * The payment source slug, or null for the enabled one.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function getSourceSlug(): ?string {
		return $this->sourceSlug;
	}//end getSourceSlug()

	/**
	 * The caller's correlation id.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function getCorrelationId(): string {
		return $this->correlationId;
	}//end getCorrelationId()

	/**
	 * Mark the command answered.
	 *
	 * @param bool $handled Whether it is answered.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function setHandled(bool $handled): void {
		$this->handled = $handled;
	}//end setHandled()

	/**
	 * Whether a listener answered the command.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function isHandled(): bool {
		return $this->handled;
	}//end isHandled()

	/**
	 * Write the submitted batch into the result slot.
	 *
	 * @param array{providerBatchId: string, provider: string, dormant: bool, lines: list<array{lineRef: string, providerPaymentId: string, status: string, reason: string}>} $result The submission.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function setResult(array $result): void {
		$this->result = $result;
	}//end setResult()

	/**
	 * The result, or null when no batch was submitted.
	 *
	 * @return array{providerBatchId: string, provider: string, dormant: bool, lines: list<array{lineRef: string, providerPaymentId: string, status: string, reason: string}>}|null
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function getResult(): ?array {
		return $this->result;
	}//end getResult()

	/**
	 * Refuse the command.
	 *
	 * @param string $reason Why, for a person reading the caller's log.
	 * @param string $code   One of {@see REFUSAL_CODES}.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function setRefusal(string $reason, string $code): void {
		$this->refusal = ['code' => $code, 'reason' => $reason];
	}//end setRefusal()

	/**
	 * The refusal, or null when not refused.
	 *
	 * @return array{code: string, reason: string}|null
	 *
	 * @spec openspec/changes/payment-batch-submission/specs/live-payment-providers/spec.md#requirement-req-lpp-011-a-sibling-app-submits-a-payment-batch-through-a-typed-command
	 */
	public function getRefusal(): ?array {
		return $this->refusal;
	}//end getRefusal()
}//end class
