<?php

/**
 * Integriq DeliveryRequested Event.
 *
 * The ADR-041 cross-app command contract for outbound deliveries: a sibling
 * Conduction app (dossiq, decidiq, ...) composes WHAT must be delivered and
 * dispatches this typed event; Integriq owns HOW it travels (transport,
 * retry, circuit breaking, dead-lettering) by fanning the request out through
 * its CloudEvents pipeline. The consumer MUST guard the dispatch with
 * class_exists() and treat an unhandled event as a refused delivery — never
 * as a delivered one.
 *
 * @category Event
 * @package  OCA\Integriq\Event
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Event;

use OCP\EventDispatcher\Event;

/**
 * Typed cross-app command: "deliver this payload on my behalf".
 *
 * Carries provenance (which app, which subject object), a delivery payload
 * reference, and a synchronous result slot the in-process listener writes:
 * `isHandled()` + `getResultId()` (the persisted CloudEvent uuid) +
 * `getMatchedSubscriptions()` (how many delivery routes picked it up — zero
 * means the request was accepted but nothing is configured to deliver it,
 * which a fail-closed consumer records as a refusal, not a success).
 *
 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
 *
 * @SuppressWarnings(PHPMD.ExcessiveParameterList) -- the ADR-041 event contract is a flat
 * readonly provenance envelope (sourceApp, subject coordinates, kind/channel, correlation);
 * folding fields into an array would untype the contract the consumer stubs must mirror
 * verbatim. Mirrors the decidiq DecisionRequestedEvent precedent.
 */
class DeliveryRequestedEvent extends Event {
	/**
	 * Whether an Integriq listener handled the request.
	 *
	 * @var bool
	 */
	private bool $handled = false;

	/**
	 * Uuid of the persisted CloudEvent `event` object, once handled.
	 *
	 * @var string|null
	 */
	private ?string $resultId = null;

	/**
	 * How many active event subscriptions matched the delivery request.
	 *
	 * @var int
	 */
	private int $matchedSubscriptions = 0;

	/**
	 * The opt-out refusal, when the delivery named a person who may not be sent it.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $refusal = null;

	/**
	 * The resolved recipient decision, set by integriq's listener before ingest.
	 *
	 * @var array<string,mixed>|null
	 */
	private ?array $recipientSelection = null;

	/**
	 * Constructor.
	 *
	 * @param string $sourceApp The requesting app id (e.g. `dossiq`).
	 * @param string $subjectRegister The OpenRegister register slug/id of the subject object.
	 * @param string $subjectSchema The schema slug/id of the subject object.
	 * @param string $subjectId The subject object id/uuid (e.g. the case id).
	 * @param string $subjectLabel Human-readable label for the subject.
	 * @param string $deliveryKind What is being delivered (e.g. `besluit-publication`).
	 * @param string $channel The requested delivery channel (e.g. `gemeenteblad`).
	 * @param array<string, mixed> $payload The delivery payload reference (composed by the source app).
	 * @param string $correlationId Caller-generated id echoed on the concluded event.
	 * @param string|null $externalReference Optional external reference (e.g. besluit identificatie).
	 * @param string|null $userId The acting Nextcloud user, or null for system-produced requests.
	 * @param array<string,mixed> $recipientDecision The per-message recipient decision: `standing`
	 *                                               (`{address, name, accountId, required, requiredBy}`),
	 *                                               `added` (`{address, name, accountId}`) and `suppressed`
	 *                                               (`{address, reason, user, at}`). Empty: none.
	 *
	 * @return void
	 */
	public function __construct(
		private readonly string $sourceApp,
		private readonly string $subjectRegister,
		private readonly string $subjectSchema,
		private readonly string $subjectId,
		private readonly string $subjectLabel,
		private readonly string $deliveryKind,
		private readonly string $channel,
		private readonly array $payload,
		private readonly string $correlationId,
		private readonly ?string $externalReference = null,
		private readonly ?string $userId = null,
		private readonly array $recipientDecision = [],
	) {
		parent::__construct();
	}//end __construct()

	/**
	 * The requesting app id.
	 *
	 * @return string The source app id.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function getSourceApp(): string {
		return $this->sourceApp;
	}//end getSourceApp()

	/**
	 * The subject object's register.
	 *
	 * @return string The register slug/id.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function getSubjectRegister(): string {
		return $this->subjectRegister;
	}//end getSubjectRegister()

	/**
	 * The subject object's schema.
	 *
	 * @return string The schema slug/id.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function getSubjectSchema(): string {
		return $this->subjectSchema;
	}//end getSubjectSchema()

	/**
	 * The subject object id.
	 *
	 * @return string The object id/uuid.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function getSubjectId(): string {
		return $this->subjectId;
	}//end getSubjectId()

	/**
	 * Human-readable subject label.
	 *
	 * @return string The label.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function getSubjectLabel(): string {
		return $this->subjectLabel;
	}//end getSubjectLabel()

	/**
	 * What is being delivered.
	 *
	 * @return string The delivery kind.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function getDeliveryKind(): string {
		return $this->deliveryKind;
	}//end getDeliveryKind()

	/**
	 * The requested delivery channel.
	 *
	 * @return string The channel.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function getChannel(): string {
		return $this->channel;
	}//end getChannel()

	/**
	 * The delivery payload reference.
	 *
	 * @return array<string, mixed> The payload.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function getPayload(): array {
		return $this->payload;
	}//end getPayload()

	/**
	 * The caller's correlation id.
	 *
	 * @return string The correlation id.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function getCorrelationId(): string {
		return $this->correlationId;
	}//end getCorrelationId()

	/**
	 * Optional external reference.
	 *
	 * @return string|null The external reference.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function getExternalReference(): ?string {
		return $this->externalReference;
	}//end getExternalReference()

	/**
	 * The acting Nextcloud user.
	 *
	 * @return string|null The user id, or null for system-produced requests.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function getUserId(): ?string {
		return $this->userId;
	}//end getUserId()

	/**
	 * Mark the request as handled by an Integriq listener.
	 *
	 * @param bool $handled Whether the request was handled.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function setHandled(bool $handled): void {
		$this->handled = $handled;
	}//end setHandled()

	/**
	 * Whether an Integriq listener handled the request.
	 *
	 * @return bool True when handled.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function isHandled(): bool {
		return $this->handled;
	}//end isHandled()

	/**
	 * Record the persisted CloudEvent uuid.
	 *
	 * @param string $resultId The event object uuid.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function setResultId(string $resultId): void {
		$this->resultId = $resultId;
	}//end setResultId()

	/**
	 * The persisted CloudEvent uuid, once handled.
	 *
	 * @return string|null The event object uuid.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function getResultId(): ?string {
		return $this->resultId;
	}//end getResultId()

	/**
	 * Record how many subscriptions matched.
	 *
	 * @param int $matchedSubscriptions The matched subscription count.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function setMatchedSubscriptions(int $matchedSubscriptions): void {
		$this->matchedSubscriptions = $matchedSubscriptions;
	}//end setMatchedSubscriptions()

	/**
	 * How many active subscriptions matched the delivery request.
	 *
	 * @return int The matched subscription count.
	 *
	 * @spec openspec/changes/archive/2026-11-12-absorb-dossiq-deliveries/specs/delivery-intake/spec.md
	 */
	public function getMatchedSubscriptions(): int {
		return $this->matchedSubscriptions;
	}//end getMatchedSubscriptions()

	/**
	 * Record that the opt-out list refused the delivery (opt-out-before-send).
	 *
	 * @param string $reason Why.
	 * @param string $code The decision code, for example `opted-out`.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-every-integriq-sender-asks-the-opt-out-list-before-it-sends-req-ooa-001
	 */
	public function setRefusal(string $reason, string $code): void {
		$this->refusal = ['code' => $code, 'reason' => $reason];
	}//end setRefusal()

	/**
	 * The opt-out refusal, when there was one.
	 *
	 * @return array<string,mixed>|null The refusal.
	 *
	 * @spec openspec/changes/archive/2026-10-07-opt-out-before-send/specs/outbound-opt-out-authority/spec.md#requirement-every-integriq-sender-asks-the-opt-out-list-before-it-sends-req-ooa-001
	 */
	public function getRefusal(): ?array {
		return $this->refusal;
	}//end getRefusal()

	/**
	 * The per-message recipient decision the caller handed over.
	 *
	 * @return array<string,mixed> The decision, or [] when the caller made none.
	 *
	 * @spec openspec/specs/message-recipient-selection/spec.md#requirement-the-recipient-decision-travels-on-the-delivery-request-req-mrs-006
	 */
	public function getRecipientDecision(): array {
		return $this->recipientDecision;
	}//end getRecipientDecision()

	/**
	 * Record the resolved recipient decision (integriq's listener).
	 *
	 * @param array<string,mixed> $selection The standing, added, suppressed and resolved parts.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/message-recipient-selection/spec.md#requirement-the-recipient-decision-travels-on-the-delivery-request-req-mrs-006
	 */
	public function setRecipientSelection(array $selection): void {
		$this->recipientSelection = $selection;
	}//end setRecipientSelection()

	/**
	 * The resolved recipient decision, or null when none was resolved.
	 *
	 * @return array<string,mixed>|null
	 *
	 * @spec openspec/specs/message-recipient-selection/spec.md#requirement-the-recipient-decision-travels-on-the-delivery-request-req-mrs-006
	 */
	public function getRecipientSelection(): ?array {
		return $this->recipientSelection;
	}//end getRecipientSelection()
}//end class
