<?php

/**
 * The polling leg of the issue-tracker sync: backfill and missed-event catch-up.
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

use Psr\Log\LoggerInterface;

/**
 * Runs a RepositoryPoll over every repository in scope (REQ-ITS-004, REQ-ITS-008).
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
 */
final class IssuePoller {

	/**
	 * The current Unix time, replaceable in tests.
	 *
	 * @var callable(): int
	 */
	private $clock;

	/**
	 * Constructor.
	 *
	 * @param InboundIssueSync        $inbound The inbound sync that writes a case.
	 * @param PollCursors             $cursors The cursor store.
	 * @param LoggerInterface         $logger  The run log.
	 * @param (callable(): int)|null  $clock   The current Unix time; null for time().
	 */
	public function __construct(
		private readonly InboundIssueSync $inbound,
		private readonly PollCursors $cursors,
		private readonly LoggerInterface $logger,
		?callable $clock=null,
	) {
		$this->clock = $clock ?? static fn (): int => time();
	}//end __construct()

	/**
	 * Poll every repository in scope; a budget pause stops the run, since every repository shares
	 * the same quota.
	 *
	 * @param IssueTrackerAdapter $adapter The tracker.
	 * @param IssueSyncConfig     $config  The configuration.
	 *
	 * @return array<string, array{result: string, fetched: int, outcomes: array<string, int>, cursor: string|null, reason: string|null}> Per repository.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function pollAll(IssueTrackerAdapter $adapter, IssueSyncConfig $config): array {
		$run    = $this->runFor();
		$scope  = new PollScope(adapter: $adapter, config: $config, now: ($this->clock)());
		$report = [];
		foreach ($config->repositories as $repository) {
			$report[$repository] = $run->run(scope: $scope, repository: $repository);
			if ($report[$repository]['result'] === RepositoryPoll::PAUSED) {
				break;
			}
		}

		return $report;
	}//end pollAll()

	/**
	 * The run that polls one repository at a time.
	 *
	 * @return RepositoryPoll
	 */
	private function runFor(): RepositoryPoll {
		return new RepositoryPoll(
			inbound: $this->inbound,
			cursors: $this->cursors,
			logger: $this->logger
		);
	}//end runFor()
}//end class
