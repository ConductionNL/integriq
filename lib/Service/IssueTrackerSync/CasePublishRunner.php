<?php

/**
 * Runs "Publish to GitHub" over a set of cases: load, publish, write the outcome back.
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

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteReaderInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\NoteDraft;
use OCA\OpenRegister\Service\ObjectService;

/**
 * The bulk entry point the flow action calls (REQ-ITS-010): reads the sync configuration and
 * the shared GitHub App connection, loads each case without RBAC (the caller is an admin),
 * publishes it with CasePublisher and saves the outcome's fields through the case store, whose
 * save is marked inbound so the write-back listener does not answer it. A dry run saves nothing.
 *
 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
 */
final class CasePublishRunner {
	/**
	 * A runner.
	 *
	 * @param IssueSyncSettings    $settings      The stored sync configuration.
	 * @param GitHubAdapterFactory $adapters      Builds the adapter on the shared App connection.
	 * @param CasePublisher        $publisher     The publisher.
	 * @param PublishCaseMapper    $mapper        Case to candidate, outcome to fields.
	 * @param IssueCaseStore       $store         Saves the fields over the stored case.
	 * @param ObjectService        $objectService Loads the cases.
	 * @param NoteReaderInterface  $notes         Reads the case's public notes, folded into the issue body.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function __construct(
		private readonly IssueSyncSettings $settings,
		private readonly GitHubAdapterFactory $adapters,
		private readonly CasePublisher $publisher,
		private readonly PublishCaseMapper $mapper,
		private readonly IssueCaseStore $store,
		private readonly ObjectService $objectService,
		private readonly NoteReaderInterface $notes,
	) {
	}//end __construct()

	/**
	 * Publish the given cases.
	 *
	 * @param list<string>         $caseIds The cases.
	 * @param ClientInterface|null $http    The HTTP client; a default one when null.
	 *
	 * @return list<array<string, mixed>> One outcome per case found; an empty list when no App connection is configured.
	 *
	 * @throws RequestBudgetPaused When the request budget is under its floor; the cases before it are saved.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function run(array $caseIds, ?ClientInterface $http=null): array {
		$target = $this->adapters->targetFor(config: $this->settings->current(), http: self::clientOr(http: $http));
		if ($target === null) {
			return [];
		}

		$cases = array_filter(array_map(fn (string $caseId): ?array => $this->load(caseId: $caseId), $caseIds));

		return array_values(array_map(fn (array $case): array => $this->publishOne(target: $target, case: $case), $cases));
	}//end run()

	/**
	 * The given HTTP client, or a default one.
	 *
	 * @param ClientInterface|null $http The client, or null.
	 *
	 * @return ClientInterface
	 */
	private static function clientOr(?ClientInterface $http): ClientInterface {
		if ($http !== null) {
			return $http;
		}

		return new Client(['timeout' => 30]);
	}//end clientOr()

	/**
	 * Publish one loaded case and save what its outcome writes.
	 *
	 * @param OutboundTarget       $target The adapter and the configuration.
	 * @param array<string, mixed> $case   The stored case.
	 *
	 * @return array<string, mixed> The outcome.
	 *
	 * @throws RequestBudgetPaused When the request budget is under its floor.
	 */
	private function publishOne(OutboundTarget $target, array $case): array {
		$candidate = $this->mapper->candidateOf(case: $case, notes: $this->publicNotes(caseId: (string) $case['id']));
		$outcome   = $this->publisher->publish(target: $target, candidate: $candidate);
		$this->saveOutcome(target: $target, written: ['case' => $case, 'outcome' => $outcome]);

		return $outcome;
	}//end publishOne()

	/**
	 * Save the fields an outcome writes over the case; nothing in a dry run or for an outcome
	 * that writes nothing.
	 *
	 * @param OutboundTarget                                                $target  The adapter and the configuration.
	 * @param array{case: array<string, mixed>, outcome: array<string, mixed>} $written The stored case and its outcome.
	 *
	 * @return void
	 */
	private function saveOutcome(OutboundTarget $target, array $written): void {
		$mapper = $this->mapper->withDefinitions(definitions: $target->config->propertyDefinitions);
		$fields = $mapper->fieldsFor(case: $written['case'], outcome: $written['outcome']);
		if ($fields !== [] && $target->config->dryRun === false) {
			$this->store->save(config: $target->config, case: ['fields' => $fields, 'id' => (string) $written['case']['id']]);
		}
	}//end saveOutcome()

	/**
	 * The case's public notes, oldest first, in the shape CasePublisher folds into the body. An
	 * internal note never leaves the instance; the outbound content guard still checks what is
	 * folded. The first page of notes (OpenRegister's default of 50) is read.
	 *
	 * @param string $caseId The case id.
	 *
	 * @return list<array{author: string, at: string, text: string}>
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	private function publicNotes(string $caseId): array {
		$notes = [];
		foreach ($this->notes->getNotesForObject(objectUuid: $caseId) as $note) {
			$text = trim((string) ($note['message'] ?? ''));
			if (($note['visibility'] ?? null) !== NoteDraft::PUBLIC_VISIBILITY || $text === '') {
				continue;
			}

			$author  = (string) ($note['actorDisplayName'] ?? $note['actorId'] ?? '');
			$notes[] = ['author' => $author, 'at' => (string) ($note['createdAt'] ?? ''), 'text' => $text];
		}

		usort($notes, static fn (array $one, array $two): int => strcmp($one['at'], $two['at']));

		return $notes;
	}//end publicNotes()

	/**
	 * A case as an array with its id, or null when it does not exist.
	 *
	 * @param string $caseId The case id.
	 *
	 * @return array<string, mixed>|null
	 */
	private function load(string $caseId): ?array {
		$found = $this->objectService->find(id: $caseId, _rbac: false, _multitenancy: false);
		if ($found === null) {
			return null;
		}

		return ['id' => $caseId] + (array) $found->getObject();
	}//end load()
}//end class
