<?php

/**
 * Unit tests for SynchronizationAction, the cron Action that runs one synchronization.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Job
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-25-bounded-jsonl-sync/specs/job-scheduling/spec.md#requirement-a-job-with-work-left-runs-again-on-the-next-tick
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Job;

use OCA\Integriq\Service\Job\SynchronizationAction;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use PHPUnit\Framework\TestCase;

/**
 * Tests for SynchronizationAction::run().
 */
class SynchronizationActionTest extends TestCase {

	/**
	 * Build the action over a service whose run returns the given result.
	 *
	 * @param array $result The synchronization log result the run returns.
	 *
	 * @return SynchronizationAction
	 */
	private function actionReturning(array $result): SynchronizationAction {
		$service = $this->createMock(SynchronizationService::class);
		$service->method('getSynchronization')->willReturn(ObjectServiceMockBuilder::objectEntity($this, ['name' => 'sync'], 'sync-1'));
		$service->method('synchronize')->willReturn(['result' => $result]);

		return new SynchronizationAction($service);
	}//end actionReturning()

	/**
	 * A run that left batches to read asks to be resumed on the next tick.
	 *
	 * @return void
	 */
	public function testRunWithBatchesLeftAsksToResumeSoon(): void {
		$response = $this->actionReturning(
			['objects' => ['found' => 2], 'resume' => ['page' => 2, 'reason' => 'batch_limit_reached']]
		)->run(['synchronizationId' => 'sync-1']);

		$this->assertSame('INFO', $response['level']);
		$this->assertTrue($response['resumeSoon']);
	}//end testRunWithBatchesLeftAsksToResumeSoon()

	/**
	 * A run that read everything keeps the job's own interval.
	 *
	 * @return void
	 */
	public function testFinishedRunDoesNotAskToResume(): void {
		$response = $this->actionReturning(['objects' => ['found' => 2]])->run(['synchronizationId' => 'sync-1']);

		$this->assertSame('INFO', $response['level']);
		$this->assertArrayNotHasKey('resumeSoon', $response);
	}//end testFinishedRunDoesNotAskToResume()

	/**
	 * A run refused because the synchronization is already running is reported as a skip.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-one-full-run-of-a-synchronization-at-a-time-and-a-failed-run-is-recorded-req-027
	 */
	public function testARefusedOverlappingRunIsReportedAsASkip(): void {
		$service = $this->createMock(SynchronizationService::class);
		$service->method('getSynchronization')->willReturn(ObjectServiceMockBuilder::objectEntity($this, ['name' => 'sync'], 'sync-1'));
		$service->method('synchronize')->willReturn(['message' => SynchronizationService::ALREADY_RUNNING, 'result' => []]);

		$response = (new SynchronizationAction($service))->run(['synchronizationId' => 'sync-1']);

		$this->assertSame('WARNING', $response['level']);
		$this->assertSame('Skipped: this synchronization is already running', $response['message']);
	}//end testARefusedOverlappingRunIsReportedAsASkip()

	/**
	 * An Error from the run (not only an Exception) is reported, with its class.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-one-full-run-of-a-synchronization-at-a-time-and-a-failed-run-is-recorded-req-027
	 */
	public function testAnErrorFromTheRunIsReportedWithItsClass(): void {
		$service = $this->createMock(SynchronizationService::class);
		$service->method('getSynchronization')->willReturn(ObjectServiceMockBuilder::objectEntity($this, ['name' => 'sync'], 'sync-1'));
		$service->method('synchronize')->willThrowException(new \TypeError('bad type'));

		$response = (new SynchronizationAction($service))->run(['synchronizationId' => 'sync-1']);

		$this->assertSame('ERROR', $response['level']);
		$this->assertSame('Failed to synchronize: TypeError: bad type', $response['message']);
	}//end testAnErrorFromTheRunIsReportedWithItsClass()

	/**
	 * A job without a synchronizationId fails with a log line saying so, and synchronises nothing.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-a-job-without-a-synchronization-says-so
	 *
	 * @return void
	 */
	public function testAJobWithoutASynchronizationIdSaysSoAndRunsNothing(): void {
		$service = $this->createMock(SynchronizationService::class);
		$service->expects($this->never())->method('getSynchronization');
		$service->expects($this->never())->method('synchronize');

		$response = (new SynchronizationAction($service))->run(['force' => true]);

		$this->assertSame('ERROR', $response['level']);
		$this->assertSame('No synchronization ID provided', $response['message']);
		$this->assertContains('No synchronization ID provided', $response['stackTrace']);
	}//end testAJobWithoutASynchronizationIdSaysSoAndRunsNothing()
}//end class
