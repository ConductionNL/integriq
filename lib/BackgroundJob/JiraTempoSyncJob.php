<?php

/**
 * Integriq Jira and Tempo sync job.
 *
 * Every 15 minutes, reads the Jira issues and Tempo worklogs changed since the last
 * complete read and upserts their dossiq cases and humaniq time entries. Does
 * nothing until the sync is enabled in its settings, and only compares while
 * `dryRun` is on (REQ-JTS-004).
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

use OCA\Integriq\Service\JiraTempoSync\CrmRead;
use OCA\Integriq\Service\JiraTempoSync\JiraTempoSyncRun;
use OCA\Integriq\Service\JiraTempoSync\JiraWebhookRegistration;
use OCA\Integriq\Service\JiraTempoSync\TempoWebhookRegistration;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Runs the Jira and Tempo sync every 15 minutes, one run at a time.
 *
 * @psalm-api
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class JiraTempoSyncJob extends TimedJob {

	/**
	 * Interval in seconds (15 minutes).
	 *
	 * @var integer
	 */
	public const INTERVAL = 900;

	/**
	 * JiraTempoSyncJob constructor.
	 *
	 * @param ITimeFactory     $time   Time factory for job scheduling.
	 * @param JiraTempoSyncRun $run    The sync run.
	 * @param LoggerInterface  $logger Logger for a failed run.
	 * @param CrmRead|null     $crm    The CRM read (AQ, BEHEER, BKISS into pipelinq), off by default.
	 * @param JiraWebhookRegistration|null $webhook Keeps the Jira webhook in step with the settings (REQ-JTS-008).
	 * @param TempoWebhookRegistration|null $tempoWebhook Keeps the Tempo subscriptions in step with the settings (REQ-JTS-016).
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function __construct(
		ITimeFactory $time,
		private readonly JiraTempoSyncRun $run,
		private readonly LoggerInterface $logger,
		private readonly CrmRead|null $crm=null,
		private readonly JiraWebhookRegistration|null $webhook=null,
		private readonly TempoWebhookRegistration|null $tempoWebhook=null,
	) {
		parent::__construct(time: $time);

		// Two runs at once would read the same window twice.
		$this->setAllowParallelRuns(allow: false);
		$this->setInterval(seconds: self::INTERVAL);

	}//end __construct()

	/**
	 * Run the sync once; a failure is logged, never rethrown into cron.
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
		$registrations = ['jira-tempo-sync.webhook.registration' => $this->webhook, 'jira-tempo-sync.tempo-webhook.registration' => $this->tempoWebhook];
		foreach ($registrations as $event => $registration) {
			$outcome = $this->guarded(event: $event, step: fn (): array|null => $registration?->ensure());
			if (is_array($outcome) === true) {
				$this->logger->info($event, $outcome);
			}
		}

		$this->guarded(event: 'jira-tempo-sync.run', step: fn (): array => $this->run->run());
		$this->guarded(event: 'jira-tempo-sync.crm', step: fn (): array|null => $this->crm?->run());
	}//end run()

	/**
	 * Run one step; a failure is logged under `<event>.failed` (the exception's
	 * class only) so the next step still runs.
	 *
	 * @param string   $event The log event.
	 * @param callable $step  The step.
	 *
	 * @return mixed The step's answer, null when it failed.
	 */
	private function guarded(string $event, callable $step): mixed {
		try {
			return $step();
		} catch (Throwable $e) {
			$this->logger->error($event.'.failed', ['exception' => get_class($e)]);
			return null;
		}
	}//end guarded()
}//end class
