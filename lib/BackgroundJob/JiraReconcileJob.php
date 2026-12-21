<?php

/**
 * Integriq Jira reconcile job.
 *
 * Once a week, gives the synced cases whose Jira issue is gone the tracker status
 * `removed-in-jira`, never deleting them (design D5). Does nothing until the sync
 * is enabled and only counts while `dryRun` is on.
 *
 * @category Cron
 * @package  OCA\Integriq\BackgroundJob
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */

declare(strict_types=1);

namespace OCA\Integriq\BackgroundJob;

use OCA\Integriq\Service\JiraTempoSync\JiraReconcile;
use OCA\Integriq\Service\JiraTempoSync\StrippenkaartSync;
use OCA\Integriq\Service\JiraTempoSync\TempoReconcile;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs the Jira reconcile and the strippenkaart pass once a week, one run at a time.
 *
 * @psalm-api
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class JiraReconcileJob extends TimedJob {

	/**
	 * Interval in seconds (one week).
	 *
	 * @var integer
	 */
	public const INTERVAL = 604800;

	/**
	 * JiraReconcileJob constructor.
	 *
	 * @param ITimeFactory    $time           Time factory for job scheduling.
	 * @param JiraReconcile   $reconcile      The case reconcile.
	 * @param TempoReconcile  $tempoReconcile The time entry reconcile.
	 * @param LoggerInterface $logger         Logger for a failed run.
	 * @param StrippenkaartSync|null $strippenkaart The prepaid-card pass into shillinq.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function __construct(
		ITimeFactory $time,
		private readonly JiraReconcile $reconcile,
		private readonly TempoReconcile $tempoReconcile,
		private readonly LoggerInterface $logger,
		private readonly StrippenkaartSync|null $strippenkaart=null,
	) {
		parent::__construct(time: $time);

		$this->setInterval(seconds: self::INTERVAL);

		// One reconcile at a time.
		$this->setAllowParallelRuns(allow: false);

	}//end __construct()

	/**
	 * Reconcile once; a failure is logged, never rethrown into cron.
	 *
	 * @param mixed $argument Task arguments (not used).
	 *
	 * @return void
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter)
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function run(mixed $argument): void {
		try {
			$this->reconcile->run();
			$this->tempoReconcile->run(today: gmdate('Y-m-d', $this->time->getTime()));
		} catch (Throwable $e) {
			$this->logger->error('jira-tempo-sync.reconcile.failed', ['exception' => get_class($e)]);
		}

		// The strippenkaart pass is a full pass of its own: a failed reconcile does not skip it.
		try {
			$this->strippenkaart?->run(today: gmdate('Y-m-d', $this->time->getTime()));
		} catch (Throwable $e) {
			$this->logger->error('jira-tempo-sync.strippenkaart.failed', ['exception' => get_class($e)]);
		}

	}//end run()
}//end class
