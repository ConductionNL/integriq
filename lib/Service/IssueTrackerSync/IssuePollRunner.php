<?php

/**
 * One polling run of the issue-tracker sync, from configuration to report.
 *
 * @category Service
 * @package  OCA\Integriq\Service\\IssueTrackerSync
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

/**
 * Reads the configuration; with no repository in scope it does nothing, and without a credential
 * it logs why and stops. Otherwise it mints installation tokens from the brokered App credential,
 * builds the GitHub adapter with a fresh request budget and polls every repository (REQ-ITS-004).
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
 */
final class IssuePollRunner {
	/**
	 * Constructor.
	 *
	 * @param IssueSyncSettings          $settings    The stored configuration.
	 * @param GitHubAdapterFactory       $adapters    Builds the adapter for the App credential.
	 * @param IssuePoller                $poller      The poller.
	 */
	public function __construct(
		private readonly IssueSyncSettings $settings,
		private readonly GitHubAdapterFactory $adapters,
		private readonly IssuePoller $poller,
	) {
	}//end __construct()

	/**
	 * Run one poll.
	 *
	 * @param ClientInterface|null $http The HTTP client; null for a new Guzzle client.
	 *
	 * @return array<string, array<string, mixed>> Per repository, as IssuePoller::pollAll reports; empty when nothing ran.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function run(?ClientInterface $http=null): array {
		$config  = $this->settings->current();
		$adapter = $this->adapters->adapterFor(config: $config, http: ($http ?? new Client(['timeout' => 30])));
		if ($adapter === null) {
			return [];
		}

		$report = $this->poller->pollAll(adapter: $adapter, config: $config);
		$this->settings->journal()->recordRun(report: $report, dryRun: $config->dryRun);

		return $report;
	}//end run()
}//end class
