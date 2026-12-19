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
		$issue = $event->issue;
		$left  = $this->leftAlone(event: $event, config: $config);
		if ($left !== null || $issue === null) {
			return ($left ?? new InboundOutcome(values: ['result' => InboundOutcome::SKIPPED, 'reason' => 'event carries no issue']));
		}

		$reference = $this->mapper->referenceFor(adapter: $config->adapter, issue: $issue);
		$existing  = $this->store->findByReference(register: $config->register, schema: $config->schema, reference: $reference);
		$caseType  = $this->caseTypeOf(existing: $existing, config: $config, issue: $issue);
		if ($caseType === null) {
			return new InboundOutcome(values: ['result' => InboundOutcome::SKIPPED, 'reason' => 'no case type for the labels and no default']);
		}

		$mapped = $this->mapper->caseFor(issue: $issue, config: $config, caseType: $caseType, current: ($existing['properties'] ?? []));

		$outcome = $this->write(config: $config, mapped: $mapped, caseId: $this->idOf(existing: $existing));
		if ($event->kind !== 'comment' || $outcome->result === InboundOutcome::PLANNED || (string) $event->comment === '') {
			return $outcome;
		}

		return $this->note(event: $event, config: $config, written: $outcome);
	}//end applyEvent()

	/**
	 * File a comment event's comment on the case just written.
	 *
	 * @param TrackerEvent    $event   The comment event.
	 * @param IssueSyncConfig $config  The configuration (user map).
	 * @param InboundOutcome  $written The case write.
	 *
	 * @return InboundOutcome
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function note(TrackerEvent $event, IssueSyncConfig $config, InboundOutcome $written): InboundOutcome {
		$userId   = $config->userFor(login: $event->sender);
		$unmapped = $written->unmapped;
		$message  = (string) $event->comment."\n\n".$event->sender.' on GitHub: '.(string) $event->commentUrl;
		if ($userId === null) {
			$unmapped[] = $event->sender;
		}

		$this->store->addNote(caseId: (string) $written->caseId, message: $message, userId: $userId);

		return new InboundOutcome(
			values: [
				'result' => InboundOutcome::NOTED,
				'reason' => 'comment filed as a note',
				'caseId' => $written->caseId,
				'fields' => $written->fields,
				'unmapped' => array_values(array_unique($unmapped)),
			]
		);
	}//end note()

	/**
	 * Why an event changes no case, or null when it may.
	 *
	 * @param TrackerEvent    $event  The verified event.
	 * @param IssueSyncConfig $config The configuration.
	 *
	 * @return InboundOutcome|null
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	private function leftAlone(TrackerEvent $event, IssueSyncConfig $config): ?InboundOutcome {
		if ($event->issue === null) {
			return new InboundOutcome(values: ['result' => InboundOutcome::SKIPPED, 'reason' => 'event carries no issue']);
		}

		if ($config->inScope(repository: $event->issue->repository) === false) {
			return new InboundOutcome(values: ['result' => InboundOutcome::OUT_OF_SCOPE, 'reason' => 'repository not in scope']);
		}

		return null;
	}//end leftAlone()

	/**
	 * The case type: an existing case keeps its own when a label changes; a new case takes the
	 * one its labels map to, or the default.
	 *
	 * @param array<string, mixed>|null $existing The existing case, if any.
	 * @param IssueSyncConfig           $config   The configuration.
	 * @param TrackerIssue              $issue    The issue.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	private function caseTypeOf(?array $existing, IssueSyncConfig $config, TrackerIssue $issue): ?string {
		$kept = ($existing['caseType'] ?? null);
		if (is_string($kept) === true && $kept !== '') {
			return $kept;
		}

		return $config->caseTypeFor(labels: $issue->labels);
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
	 * Write the case, or plan the write in a dry run.
	 *
	 * @param IssueSyncConfig                                               $config The configuration.
	 * @param array{fields: array<string, mixed>, unmapped: list<string>}   $mapped The mapped case.
	 * @param string|null                                                   $caseId The case to update, null to create.
	 *
	 * @return InboundOutcome
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function write(IssueSyncConfig $config, array $mapped, ?string $caseId): InboundOutcome {
		if ($config->dryRun === true) {
			return new InboundOutcome(
				values: [
					'result' => InboundOutcome::PLANNED,
					'reason' => 'dry run',
					'caseId' => $caseId,
					'fields' => $mapped['fields'],
					'unmapped' => $mapped['unmapped'],
				]
			);
		}

		$savedId = $this->store->save(register: $config->register, schema: $config->schema, fields: $mapped['fields'], id: $caseId);
		$result  = InboundOutcome::UPDATED;
		if ($caseId === null) {
			$result = InboundOutcome::CREATED;
		}

		return new InboundOutcome(values: ['result' => $result, 'caseId' => $savedId, 'fields' => $mapped['fields'], 'unmapped' => $mapped['unmapped']]);
	}//end write()
}//end class
