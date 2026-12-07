<?php

/**
 * Golden tests for FlowAction::run.
 *
 * Re-pinned 2026-11-30 when FlowAction moved onto EngineFlowRunner
 * (retire-integriq-flow-schema task 3): the trace reads `Running flow: <id>`
 * in place of `Getting flow` + `Running flow`, and a refusal reports the
 * runner's reason.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Job
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Job;

use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\Integriq\Service\Job\FlowAction;
use PHPUnit\Framework\TestCase;

/**
 * Pins the whole job response — level, message and stack trace — of every path.
 */
class FlowActionGoldenTest extends TestCase {

	/**
	 * Run the action over a runner that answers as given.
	 *
	 * @param array $argument The job argument.
	 * @param array $answer   The runner's answer.
	 *
	 * @return array The response.
	 */
	private function respond(array $argument, array $answer = []): array {
		$runner = $this->createMock(originalClassName: EngineFlowRunnerInterface::class);
		$runner->method('run')->with('7', 'cron')->willReturn($answer);

		return (new FlowAction(engineFlowRunner: $runner))->run(argument: $argument);

	}//end respond()

	/**
	 * Every path's response.
	 *
	 * @return void
	 */
	public function testEveryResponse(): void {
		$start = ['Check for a valid flow ID', 'Running flow: 7'];
		$this->assertSame(
			expected: ['stackTrace' => ['Check for a valid flow ID', 'No flow ID provided'], 'message' => 'No flow ID provided', 'level' => 'ERROR'],
			actual: $this->respond(argument: [])
		);
		$this->assertSame(
			expected: ['stackTrace' => array_merge($start, ['Flow not found: 7']), 'message' => 'Flow not found: 7', 'level' => 'WARNING'],
			actual: $this->respond(argument: ['flowId' => 7], answer: ['status' => 404, 'data' => ['error' => 'Flow not found']])
		);
		$this->assertSame(
			expected: ['stackTrace' => array_merge($start, ['Failed to run flow: boom']), 'message' => 'Failed to run flow: boom', 'level' => 'ERROR'],
			actual: $this->respond(
				argument: ['flowId' => '7'],
				answer: ['status' => 500, 'data' => ['error' => 'Failed to run flow: boom'], 'reason' => 'boom']
			)
		);
		$refused = 'Failed to run flow: No user to run this flow as';
		$this->assertSame(
			expected: ['stackTrace' => array_merge($start, [$refused]), 'message' => $refused, 'level' => 'ERROR'],
			actual: $this->respond(argument: ['flowId' => '7'], answer: ['status' => 403, 'data' => ['error' => 'No user to run this flow as']])
		);

		$levels = [
			'completed' => 'SUCCESS',
			'dead_letter' => 'WARNING',
			'suspended' => 'WARNING',
			'failed' => 'ERROR',
			'stopped' => 'ERROR',
			'running' => 'SUCCESS',
			'' => 'SUCCESS',
		];
		foreach ($levels as $status => $level) {
			$message = 'Flow run ended with status: '.$status;
			$data = [];
			if ($status !== '') {
				$data = ['status' => $status];
			}

			$this->assertSame(
				expected: ['stackTrace' => array_merge($start, [$message]), 'message' => $message, 'level' => $level],
				actual: $this->respond(argument: ['flowId' => '7'], answer: ['status' => 200, 'data' => $data]),
				message: 'status '.$status
			);
		}

	}//end testEveryResponse()
}//end class
