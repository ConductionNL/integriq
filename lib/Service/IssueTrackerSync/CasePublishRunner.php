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
use OCA\OpenRegister\Service\ObjectService;

/**
 * The bulk entry point the flow action calls (REQ-ITS-010): reads the sync configuration and
 * the shared GitHub App connection, loads each case without RBAC (the caller is an admin),
 * publishes it with CasePublisher and saves the outcome's fields through the case store, whose
 * save is marked inbound so the write-back listener does not answer it. A dry run saves nothing.
 *
 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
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
	 *
	 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function __construct(
		private readonly IssueSyncSettings $settings,
		private readonly GitHubAdapterFactory $adapters,
		private readonly CasePublisher $publisher,
		private readonly PublishCaseMapper $mapper,
		private readonly IssueCaseStore $store,
		private readonly ObjectService $objectService,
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
	 * @spec openspec/changes/case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function run(array $caseIds, ?ClientInterface $http=null): array {
		$config  = $this->settings->current();
		$adapter = $this->adapters->adapterFor(config: $config, http: ($http ?? new Client(['timeout' => 30])));
		if ($adapter === null) {
			return [];
		}

		$target   = new OutboundTarget(adapter: $adapter, config: $config);
		$outcomes = [];
		foreach ($caseIds as $caseId) {
			$case = $this->load(caseId: $caseId);
			if ($case !== null) {
				$outcomes[] = $this->publishOne(target: $target, case: $case);
			}
		}

		return $outcomes;
	}//end run()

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
		$outcome = $this->publisher->publish(target: $target, candidate: $this->mapper->candidateOf(case: $case));
		$fields  = $this->mapper->fieldsFor(case: $case, outcome: $outcome, definitions: $target->config->propertyDefinitions);
		if ($fields !== [] && $target->config->dryRun === false) {
			$this->store->save(config: $target->config, case: ['fields' => $fields, 'id' => (string) $case['id']]);
		}

		return $outcome;
	}//end publishOne()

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
