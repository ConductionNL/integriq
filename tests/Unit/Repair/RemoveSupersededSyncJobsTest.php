<?php
/**
 * Unit tests for the RemoveSupersededSyncJobs repair step.
 *
 * @category Test
 * @package  OCA\Integriq\Tests
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use OCA\Integriq\BackgroundJob\IssueTrackerPollJob;
use OCA\Integriq\BackgroundJob\IssueWriteBackJob;
use OCA\Integriq\Repair\RemoveSupersededSyncJobs;
use OCP\BackgroundJob\IJobList;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/issue-tracker-sync/spec.md#requirement-the-old-github-issue-sync-runs-no-more-req-its-021
 */
#[CoversClass(\OCA\Integriq\Repair\RemoveSupersededSyncJobs::class)]
final class RemoveSupersededSyncJobsTest extends TestCase {

	/**
	 * An upgrade removes every scheduled instance of the old poll and write-back jobs.
	 *
	 * @return void
	 */
	public function testAnUpgradeRemovesTheOldJobs(): void {
		$removed = [];
		$jobList = $this->createMock(originalClassName: IJobList::class);
		$jobList->method('remove')->willReturnCallback(static function ($job, $argument = null) use (&$removed): void {
			$removed[] = [$job, $argument];
		});

		(new RemoveSupersededSyncJobs(jobList: $jobList, logger: $this->createMock(originalClassName: LoggerInterface::class)))
			->run($this->createMock(originalClassName: IOutput::class));

		$this->assertSame(
			expected: [[IssueTrackerPollJob::class, null], [IssueWriteBackJob::class, null]],
			actual: $removed
		);
	}//end testAnUpgradeRemovesTheOldJobs()

	/**
	 * A removal that fails is reported and the next job is still removed.
	 *
	 * @return void
	 */
	public function testAFailedRemovalDoesNotStopTheUpgrade(): void {
		$removed = [];
		$jobList = $this->createMock(originalClassName: IJobList::class);
		$jobList->method('remove')->willReturnCallback(static function ($job) use (&$removed): void {
			if ($job === IssueTrackerPollJob::class) {
				throw new RuntimeException('database gone');
			}

			$removed[] = $job;
		});
		$output = $this->createMock(originalClassName: IOutput::class);
		$output->expects($this->once())->method('warning');

		(new RemoveSupersededSyncJobs(jobList: $jobList, logger: $this->createMock(originalClassName: LoggerInterface::class)))->run($output);

		$this->assertSame(expected: [IssueWriteBackJob::class], actual: $removed);
	}//end testAFailedRemovalDoesNotStopTheUpgrade()
}//end class
