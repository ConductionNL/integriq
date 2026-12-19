<?php

/**
 * Applies an inbound tracker event to its case.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\IssueTrackerSync;

/**
 * The inbound leg: a verified tracker event becomes a case create or update. An issue outside
 * the configured scope is never read further (REQ-ITS-001); an issue no label maps and no
 * default covers is skipped; with dry run on, the write is planned and not made (REQ-ITS-008).
 *
 * A comment event brings the case up to date with its issue and files the comment as a note,
 * under the mapped user of the comment's author or, for an unmapped login, under the webhook's
 * account with the login named in the note.
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class InboundIssueSync {
	/**
	 * Constructor.
	 *
	 * @param IssueCaseStore      $store      The case store.
	 * @param IssueCaseMapper     $mapper     Maps an issue onto its case fields.
	 * @param ProcessedDeliveries $deliveries The delivery ids already processed.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function __construct(
		private readonly IssueCaseStore $store,
		private readonly IssueCaseMapper $mapper,
		private readonly ProcessedDeliveries $deliveries,
	) {
	}//end __construct()

	/**
	 * Apply one event, once: a delivery id that was processed before changes nothing.
	 *
	 * @param TrackerEvent    $event  The verified event.
	 * @param IssueSyncConfig $config The configuration.
	 *
	 * @return InboundOutcome
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function apply(TrackerEvent $event, IssueSyncConfig $config): InboundOutcome {
		if ($this->deliveries->seen(deliveryId: $event->deliveryId) === true) {
			return new InboundOutcome(values: ['result' => InboundOutcome::DUPLICATE, 'reason' => 'delivery already processed']);
		}

		$outcome = $this->applyEvent(event: $event, config: $config);
		if ($outcome->result !== InboundOutcome::PLANNED) {
			$this->deliveries->record(deliveryId: $event->deliveryId);
		}

		return $outcome;
	}//end apply()

	/**
	 * Apply one event.
	 *
	 * @param TrackerEvent    $event  The verified event.
	 * @param IssueSyncConfig $config The configuration.
	 *
	 * @return InboundOutcome
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	private function applyEvent(TrackerEvent $event, IssueSyncConfig $config): InboundOutcome {
		if ($event->issue === null) {
			return new InboundOutcome(values: ['result' => InboundOutcome::SKIPPED, 'reason' => 'event carries no issue']);
		}

		$outcome = $this->applyIssue(issue: $event->issue, config: $config);
		if (self::wantsNote(event: $event, outcome: $outcome) === false) {
			return $outcome;
		}

		return $this->note(event: $event, written: ['outcome' => $outcome, 'userId' => $config->userFor(login: $event->sender)]);
	}//end applyEvent()

	/**
	 * Whether the event's comment becomes a note: a comment event with text, on a case that was
	 * written (not planned in a dry run).
	 *
	 * @param TrackerEvent   $event   The event.
	 * @param InboundOutcome $outcome The case write.
	 *
	 * @return boolean
	 */
	private static function wantsNote(TrackerEvent $event, InboundOutcome $outcome): bool {
		if ($event->kind !== 'comment' || (string) $event->comment === '') {
			return false;
		}

		return ($outcome->caseId !== null && $outcome->result !== InboundOutcome::PLANNED);
	}//end wantsNote()

	/**
	 * Bring the case of one issue up to date, from a webhook or from the polling job: scope check,
	 * case type, then create or update (or, in a dry run, plan it).
	 *
	 * @param TrackerIssue    $issue  The issue as the tracker has it now.
	 * @param IssueSyncConfig $config The configuration.
	 *
	 * @return InboundOutcome
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function applyIssue(TrackerIssue $issue, IssueSyncConfig $config): InboundOutcome {
		if ($config->inScope(repository: $issue->repository) === false) {
			return new InboundOutcome(values: ['result' => InboundOutcome::OUT_OF_SCOPE, 'reason' => 'repository not in scope']);
		}

		$reference = $this->mapper->referenceFor(adapter: $config->adapter, issue: $issue);
		$existing  = $this->store->findByReference(config: $config, reference: $reference);
		$caseType  = self::caseTypeOf(existing: $existing, fallback: $config->caseTypeFor(labels: $issue->labels));
		if ($caseType === null) {
			return new InboundOutcome(values: ['result' => InboundOutcome::SKIPPED, 'reason' => 'no case type for the labels and no default']);
		}

		$context = new CaseContext(config: $config, caseType: $caseType, current: ($existing['properties'] ?? []));
		$mapped  = $this->mapper->caseFor(issue: $issue, context: $context);

		return $this->write(config: $config, mapped: ($mapped + ['caseId' => $this->idOf(existing: $existing)]));
	}//end applyIssue()

	/**
	 * File the event's comment as a note on the written case, under the mapped user of its author,
	 * or under the webhook's account with the login named and reported as unmapped.
	 *
	 * @param TrackerEvent                                        $event   The comment event.
	 * @param array{outcome: InboundOutcome, userId: string|null} $written The case write and the author's mapped user.
	 *
	 * @return InboundOutcome
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function note(TrackerEvent $event, array $written): InboundOutcome {
		$outcome  = $written['outcome'];
		$unmapped = $outcome->unmapped;
		if ($written['userId'] === null) {
			$unmapped[] = $event->sender;
		}

		$message = (string) $event->comment."\n\n".$event->sender.' on GitHub: '.(string) $event->commentUrl;
		$this->store->addNote(caseId: (string) $outcome->caseId, note: ['message' => $message, 'userId' => $written['userId']]);

		$values = ['caseId' => $outcome->caseId, 'fields' => $outcome->fields, 'unmapped' => array_values(array_unique($unmapped))];

		return new InboundOutcome(values: $values + ['result' => InboundOutcome::NOTED, 'reason' => 'comment filed as a note']);
	}//end note()

	/**
	 * The case type: an existing case keeps its own when a label changes; a new case takes the
	 * one its labels map to, or the default.
	 *
	 * @param array<string, mixed>|null $existing The existing case, if any.
	 * @param string|null               $fallback The case type the issue's labels map to, or the default.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	private static function caseTypeOf(array|null $existing, string|null $fallback): string|null {
		$kept = ($existing['caseType'] ?? null);
		if (is_string($kept) === true && $kept !== '') {
			return $kept;
		}

		return $fallback;
	}//end caseTypeOf()

	/**
	 * The id of an existing case, or null.
	 *
	 * @param array<string, mixed>|null $existing The existing case, if any.
	 *
	 * @return string|null
	 */
	private function idOf(?array $existing): ?string {
		$id = ($existing['id'] ?? null);
		if ($id === null || $id === '') {
			return null;
		}

		return (string) $id;
	}//end idOf()

	/**
	 * Create or update the case, or, in a dry run, only plan it.
	 *
	 * @param IssueSyncConfig      $config The configuration.
	 * @param array<string, mixed> $mapped The mapped case (fields, unmapped) and the id to update (caseId, null to create).
	 *
	 * @return InboundOutcome
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-a-dry-run-writes-nothing-req-its-008
	 */
	private function write(IssueSyncConfig $config, array $mapped): InboundOutcome {
		$values = ['caseId' => $mapped['caseId'], 'fields' => $mapped['fields'], 'unmapped' => $mapped['unmapped']];
		if ($config->dryRun === true) {
			return new InboundOutcome(values: $values + ['result' => InboundOutcome::PLANNED, 'reason' => 'dry run']);
		}

		$values['result'] = InboundOutcome::UPDATED;
		if ($mapped['caseId'] === null) {
			$values['result'] = InboundOutcome::CREATED;
		}

		$values['caseId'] = $this->store->save(config: $config, case: ['fields' => $mapped['fields'], 'id' => $mapped['caseId']]);

		return new InboundOutcome(values: $values);
	}//end write()
}//end class
