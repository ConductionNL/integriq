<?php

/**
 * Polls the repositories in scope of the issue-tracker sync.
 *
 * @category BackgroundJob
 * @package  OCA\Integriq\BackgroundJob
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

namespace OCA\Integriq\BackgroundJob;

use OCA\Integriq\Service\IssueTrackerSync\IssuePollRunner;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\IJob;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Every 15 minutes: the polling fallback of the issue-tracker sync, which also backfills a
 * repository the first time it is in scope. One run at a time, so a cursor is never moved twice.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
 */
class IssueTrackerPollJob extends TimedJob {
	/**
	 * Seconds between runs.
	 */
	private const INTERVAL = 900;

	/**
	 * Constructor.
	 *
	 * @param ITimeFactory     $time   The time factory.
	 * @param IssuePollRunner  $runner The polling run.
	 * @param LoggerInterface  $logger The logger.
	 */
	public function __construct(
		ITimeFactory $time,
		private readonly IssuePollRunner $runner,
		private readonly LoggerInterface $logger,
	) {
		parent::__construct(time: $time);
		// One run at a time, so a cursor never moves twice; webhooks carry the urgent changes.
		$this->setAllowParallelRuns(allow: false);
		$this->setTimeSensitivity(sensitivity: IJob::TIME_INSENSITIVE);
		$this->setInterval(seconds: self::INTERVAL);
	}//end __construct()

	/**
	 * Run one poll.
	 *
	 * @param mixed $argument Unused.
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) $argument is Nextcloud's TimedJob::run() signature.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function run(mixed $argument): void {
		$report = [];
		try {
			$report = $this->runner->run();
		} catch (Throwable $e) {
			$this->logger->error('Issue-tracker sync poll failed ('.$e::class.').');
		}

		if ($report !== []) {
			$this->logger->info('Issue-tracker sync poll complete', ['repositories' => $report]);
		}
	}//end run()
}//end class
