<?php

/**
 * Unit tests for FlowAction — the cron Action that runs a flow on OpenRegister's engine.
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
 * @spec openspec/specs/job-management/spec.md#requirement-flowaction-runs-a-flow-as-a-scheduled-job-req-job-003
 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Job;

use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\Integriq\Service\Job\FlowAction;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * FlowAction asks the engine runner for a `cron` run and maps its answer onto the job_log level.
 */
class FlowActionTest extends TestCase {

	/**
	 * The runner the action asks.
	 *
	 * @var EngineFlowRunnerInterface&MockObject
	 */
	private $runner;

	/**
	 * The action under test.
	 *
	 * @var FlowAction
	 */
	private FlowAction $action;

	/**
	 * Set up fixtures.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->runner = $this->createMock(originalClassName: EngineFlowRunnerInterface::class);
		$this->action = new FlowAction(engineFlowRunner: $this->runner);

	}//end setUp()

	/**
	 * No flowId → ERROR, and nothing is run.
	 *
	 * @return void
	 */
	public function testRunWithoutFlowIdReturnsError(): void {
		$this->runner->expects($this->never())->method('run');

		$result = $this->action->run(argument: []);

		$this->assertSame(expected: 'ERROR', actual: $result['level']);
		$this->assertSame(expected: 'No flow ID provided', actual: $result['message']);

	}//end testRunWithoutFlowIdReturnsError()

	/**
	 * The flow runs as a `cron` run of the job's flowId.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-management/spec.md#scenario-a-job-configured-with-flowaction-runs-the-referenced-flow
	 */
	public function testTheFlowRunsAsACronRun(): void {
		$this->runner->expects($this->once())
			->method('run')
			->with('flow-1', 'cron')
			->willReturn(['status' => 200, 'data' => ['uuid' => 'run-1', 'status' => 'completed']]);

		$result = $this->action->run(argument: ['flowId' => 'flow-1']);

		$this->assertSame(expected: 'SUCCESS', actual: $result['level']);
		$this->assertSame(expected: 'Flow run ended with status: completed', actual: $result['message']);

	}//end testTheFlowRunsAsACronRun()

	/**
	 * An unknown flow id → WARNING.
	 *
	 * @return void
	 */
	public function testRunWithUnknownFlowIdReturnsWarning(): void {
		$this->runner->method('run')->willReturn(['status' => 404, 'data' => ['error' => 'Flow not found']]);

		$result = $this->action->run(argument: ['flowId' => 'missing']);

		$this->assertSame(expected: 'WARNING', actual: $result['level']);
		$this->assertSame(expected: 'Flow not found: missing', actual: $result['message']);

	}//end testRunWithUnknownFlowIdReturnsWarning()

	/**
	 * A run the engine refuses (a job without a user, ADR-099) → ERROR with the engine's reason.
	 *
	 * @return void
	 */
	public function testARefusedRunIsAnErrorWithTheReason(): void {
		$this->runner->method('run')->willReturn(
			['status' => 403, 'data' => ['error' => 'There is no signed-in user'], 'reason' => 'There is no signed-in user']
		);

		$result = $this->action->run(argument: ['flowId' => 'flow-1']);

		$this->assertSame(expected: 'ERROR', actual: $result['level']);
		$this->assertSame(expected: 'Failed to run flow: There is no signed-in user', actual: $result['message']);

	}//end testARefusedRunIsAnErrorWithTheReason()

	/**
	 * A dead-lettered run → WARNING; a stopped or failed one → ERROR, the
	 * failure named in the message and the stack trace.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/job-management/spec.md#scenario-a-failing-flow-run-is-reflected-as-an-error-level-job-log
	 */
	public function testEndStatusesMapToLevels(): void {
		$this->runner->method('run')->willReturnOnConsecutiveCalls(
			['status' => 500, 'data' => ['status' => 'dead_letter']],
			['status' => 500, 'data' => ['status' => 'stopped']],
			['status' => 500, 'data' => ['status' => 'failed']]
		);

		$this->assertSame(expected: 'WARNING', actual: $this->action->run(argument: ['flowId' => 'flow-1'])['level']);
		$this->assertSame(expected: 'ERROR', actual: $this->action->run(argument: ['flowId' => 'flow-1'])['level']);

		$failed = $this->action->run(argument: ['flowId' => 'flow-1']);
		$this->assertSame(expected: 'ERROR', actual: $failed['level']);
		$this->assertSame(expected: 'Flow run ended with status: failed', actual: $failed['message']);
		$this->assertContains(needle: 'Flow run ended with status: failed', haystack: $failed['stackTrace']);

	}//end testEndStatusesMapToLevels()
}//end class
