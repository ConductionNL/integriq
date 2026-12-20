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
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class InboundIssueSync {
	/**
	 * Constructor.
	 *
	 * @param IssueCaseStore      $store      The case store.
	 * @param IssueCaseMapper     $mapper     Maps an issue onto its case fields.
	 * @param ProcessedDeliveries $deliveries The delivery ids already processed.
	 * @param IssueSyncState      $state      The last synced hashes and the conflict audit.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function __construct(
		private readonly IssueCaseStore $store,
		private readonly IssueCaseMapper $mapper,
		private readonly ProcessedDeliveries $deliveries,
		private readonly IssueSyncState $state,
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
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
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
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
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
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function applyIssue(TrackerIssue $issue, IssueSyncConfig $config): InboundOutcome {
		if ($config->inScope(repository: $issue->repository) === false) {
			return new InboundOutcome(values: ['result' => InboundOutcome::OUT_OF_SCOPE, 'reason' => 'repository not in scope']);
		}

		$reference = $this->mapper->referenceFor(adapter: $config->adapter, issue: $issue);
		$existing  = $this->store->findByReference(config: $config, reference: $reference);
		$pending   = $this->pendingPublish(reference: $reference, existing: $existing);
		if ($pending !== null) {
			return $pending;
		}

		return $this->applyToCase(issue: $issue, pair: ['config' => $config, 'reference' => $reference, 'existing' => $existing]);
	}//end applyIssue()

	/**
	 * The outcome for an issue the sync created from a case whose link is still being saved
	 * (REQ-ITS-010): the case exists, so a second one is never created; a comment still lands on
	 * it as a note. Null for any other issue.
	 *
	 * @param string                    $reference The issue reference.
	 * @param array<string, mixed>|null $existing  The case found by the reference, or null.
	 *
	 * @return InboundOutcome|null
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	private function pendingPublish(string $reference, ?array $existing): ?InboundOutcome {
		$published = $this->state->published()->caseOf(reference: $reference);
		if ($existing !== null || $published === null) {
			return null;
		}

		$reason = 'issue was published from a case; its link is being saved';

		return new InboundOutcome(values: ['result' => InboundOutcome::SKIPPED, 'reason' => $reason, 'caseId' => $published]);
	}//end pendingPublish()

	/**
	 * Case type, mapping and settling for an issue in scope, then the write.
	 *
	 * @param TrackerIssue                                                                       $issue The issue.
	 * @param array{config: IssueSyncConfig, reference: string, existing: array<string, mixed>|null} $pair  The configuration, the reference
	 *                                                                                                and the stored case.
	 *
	 * @return InboundOutcome
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function applyToCase(TrackerIssue $issue, array $pair): InboundOutcome {
		$config   = $pair['config'];
		$existing = $pair['existing'];
		$caseType = self::caseTypeOf(existing: $existing, fallback: $config->caseTypeFor(labels: $issue->labels));
		if ($caseType === null) {
			return new InboundOutcome(values: ['result' => InboundOutcome::SKIPPED, 'reason' => 'no case type for the labels and no default']);
		}

		$context = new CaseContext(config: $config, caseType: $caseType, current: ($existing['properties'] ?? []));
		$mapped  = $this->mapper->caseFor(issue: $issue, context: $context);
		$settled = $this->state->settle(pair: ['reference' => $pair['reference'], 'existing' => $existing, 'issue' => $issue], mapped: $mapped);

		return $this->writeChanged(config: $config, settled: $settled + ['caseId' => $this->idOf(existing: $existing), 'existing' => $existing]);
	}//end applyToCase()

	/**
	 * Write a settled case, unless saving it would change nothing on the stored case: then only
	 * the hashes and conflicts are kept and the outcome is `skipped` (REQ-ITS-007).
	 *
	 * @param IssueSyncConfig      $config  The configuration.
	 * @param array<string, mixed> $settled The settled case plus caseId and the stored case (existing, or null).
	 *
	 * @return InboundOutcome
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	private function writeChanged(IssueSyncConfig $config, array $settled): InboundOutcome {
		$existing = $settled['existing'];
		if ($existing === null || $this->state->unchanged(stored: $existing, fields: $settled['fields']) === false) {
			return $this->write(config: $config, mapped: $settled);
		}

		$this->keep(config: $config, settled: $settled);
		$values = ['caseId' => $settled['caseId'], 'fields' => [], 'unmapped' => $settled['unmapped']];

		return new InboundOutcome(values: $values + ['result' => InboundOutcome::SKIPPED, 'reason' => 'nothing changed']);
	}//end writeChanged()

	/**
	 * File the event's comment as a note on the written case, under the mapped user of its author,
	 * or under the webhook's account with the login named and reported as unmapped.
	 *
	 * @param TrackerEvent                                        $event   The comment event.
	 * @param array{outcome: InboundOutcome, userId: string|null} $written The case write and the author's mapped user.
	 *
	 * @return InboundOutcome
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function note(TrackerEvent $event, array $written): InboundOutcome {
		$outcome  = $written['outcome'];
		$unmapped = $outcome->unmapped;
		if ($written['userId'] === null) {
			$unmapped[] = $event->sender;
			$this->state->unmapped(logins: [$event->sender]);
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
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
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
	 * Record a settled pair's synced hashes, its unmapped logins and put its conflicts on the case's
	 * audit trail; a dry run keeps none of them.
	 *
	 * @param IssueSyncConfig      $config  The configuration.
	 * @param array<string, mixed> $settled The settled pair: reference, synced, conflicts and caseId.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
	 */
	private function keep(IssueSyncConfig $config, array $settled): void {
		if ($config->dryRun === true) {
			return;
		}

		$this->state->record(reference: $settled['reference'], values: $settled['synced']);
		$this->state->unmapped(logins: ($settled['unmapped'] ?? []));
		foreach ($settled['conflicts'] as $conflict) {
			$this->state->conflict(caseId: (string) $settled['caseId'], conflict: $conflict);
		}
	}//end keep()

	/**
	 * Create or update the case, or, in a dry run, only plan it.
	 *
	 * @param IssueSyncConfig      $config The configuration.
	 * @param array<string, mixed> $mapped The settled case (fields, unmapped, reference, synced, conflicts) and caseId (null to create).
	 *
	 * @return InboundOutcome
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-a-dry-run-writes-nothing-req-its-008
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

		$this->state->record(reference: $mapped['reference'], values: $mapped['synced']);
		$values['caseId'] = $this->store->save(config: $config, case: ['fields' => $mapped['fields'], 'id' => $mapped['caseId']]);
		$settled = ['conflicts' => $mapped['conflicts'], 'caseId' => $values['caseId'], 'reference' => $mapped['reference'], 'synced' => []];
		$this->keep(config: $config, settled: ($settled + ['unmapped' => $mapped['unmapped']]));

		return new InboundOutcome(values: $values);
	}//end write()
}//end class
