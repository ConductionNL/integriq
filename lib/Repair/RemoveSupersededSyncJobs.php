<?php

/**
 * Repair step that removes the scheduled instances of background jobs a configuration package replaced.
 *
 * @category Repair
 * @package  OCA\Integriq\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Repair;

use OCA\Integriq\BackgroundJob\IssueTrackerPollJob;
use OCA\Integriq\BackgroundJob\IssueWriteBackJob;
use OCP\BackgroundJob\IJobList;
use OCP\Migration\IOutput;
use OCP\Migration\IRepairStep;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Removes every scheduled instance of a job whose work now runs as flows of a configuration package.
 *
 * Taking a `<job>` out of appinfo/info.xml stops new registrations only: Nextcloud never removes a
 * row it already holds, and a queued job deferred by a listener is not in info.xml at all. So the
 * rows go here. The classes stay until the old code is deleted, so a row that survives does no harm
 * beyond one run. Idempotent: removing an absent job matches nothing.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/issue-tracker-sync/spec.md#requirement-the-old-github-issue-sync-runs-no-more-req-its-021
 *
 * @psalm-suppress UnusedClass Nextcloud instantiates repair steps from appinfo/info.xml.
 */
class RemoveSupersededSyncJobs implements IRepairStep {

	/**
	 * The jobs whose work a configuration package's flows took over.
	 *
	 * @var list<class-string<\OCP\BackgroundJob\IJob>>
	 */
	private const SUPERSEDED_JOB_CLASSES = [
		IssueTrackerPollJob::class,
		IssueWriteBackJob::class,
	];

	/**
	 * @param IJobList        $jobList The background job list.
	 * @param LoggerInterface $logger  The logger.
	 */
	public function __construct(
		private readonly IJobList $jobList,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The step's name, as shown by `occ upgrade`.
	 *
	 * @return string The name.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/issue-tracker-sync/spec.md#requirement-the-old-github-issue-sync-runs-no-more-req-its-021
	 */
	public function getName(): string {
		return 'Remove scheduled background jobs that configuration package flows replaced';
	}//end getName()

	/**
	 * Remove every scheduled instance of each superseded job. A failure is reported, never raised.
	 *
	 * @param IOutput $output The upgrade output.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/issue-tracker-sync/spec.md#requirement-the-old-github-issue-sync-runs-no-more-req-its-021
	 */
	public function run(IOutput $output): void {
		foreach (self::SUPERSEDED_JOB_CLASSES as $class) {
			try {
				$this->jobList->remove($class);
				$output->info('Removed scheduled background job: '.$class);
			} catch (Throwable $e) {
				$this->logger->warning('[RemoveSupersededSyncJobs] Could not remove '.$class.': '.$e->getMessage(), ['app' => 'integriq']);
				$output->warning('Could not remove '.$class.': '.$e->getMessage());
			}
		}
	}//end run()
}//end class
