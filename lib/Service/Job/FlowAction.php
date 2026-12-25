<?php

/**
 * Integriq Flow Action.
 *
 * Cron action that runs a flow on OpenRegister's flow engine, as the job's
 * user (retire-integriq-flow-schema task 3). Implements
 * the same duck-typed `run(array $arguments): array` contract as
 * `SynchronizationAction`/`PingAction` — resolved by
 * `JobService::executeJob()` via `jobClass` on a `job` OR object, no new
 * Action interface introduced (job-management REQ-JOB-003).
 *
 * @category Action
 * @package  OCA\Integriq\Service\Job
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/job-management/spec.md#requirement-flowaction-runs-a-flow-as-a-scheduled-job-req-job-003
 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Job;

use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCP\AppFramework\Http;

/**
 * Runs a flow (via `EngineFlowRunnerInterface::run()`) as a scheduled job Action.
 *
 * @spec openspec/specs/job-management/spec.md#requirement-flowaction-runs-a-flow-as-a-scheduled-job-req-job-003
 */
class FlowAction {

	/**
	 * Flow_run.status values that map to job_log level `ERROR`.
	 *
	 * @var array<int, string>
	 */
	private const ERROR_STATUSES = ['failed', 'stopped'];

	/**
	 * Constructor.
	 *
	 * @param EngineFlowRunnerInterface $engineFlowRunner Runs the flow on OpenRegister's flow engine.
	 *
	 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function __construct(
		private EngineFlowRunnerInterface $engineFlowRunner,
	) {
	}//end __construct()

	/**
	 * Execute the flow referenced by `$argument['flowId']`.
	 *
	 * The flow runs as the job's user: `JobService::executeJob()` makes the
	 * job's `userId` the session user before calling this. A job without one
	 * has no user, and OpenRegister's engine refuses an unattributed run
	 * (ADR-099); that refusal is logged as the job's ERROR, not retried.
	 *
	 * `level` is derived from the resulting run's status: `SUCCESS`
	 * for `completed`, `WARNING` for `dead_letter`/`suspended`, `ERROR` for
	 * `failed`/`stopped` — so `JobService::executeJob()`'s existing
	 * `job_log` persistence requires no changes to handle flow-backed jobs
	 * (job-management REQ-JOB-003).
	 *
	 * @param array $argument An array of arguments; MUST include `flowId`.
	 *
	 * @return array `{level, message, stackTrace}`, matching `SynchronizationAction::run()`'s return shape.
	 *
	 * @spec openspec/specs/job-management/spec.md#requirement-flowaction-runs-a-flow-as-a-scheduled-job-req-job-003
	 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function run(array $argument = []): array {
		$response = [];

		$response['message'] = $response['stackTrace'][] = 'Check for a valid flow ID';
		if (isset($argument['flowId']) === false) {
			$response['level'] = 'ERROR';
			$response['stackTrace'][] = $response['message'] = 'No flow ID provided';

			return $response;
		}

		$flowId = (string)$argument['flowId'];

		$response['stackTrace'][] = 'Running flow: ' . $flowId;
		$answer = $this->engineFlowRunner->run(flowId: $flowId, triggerSource: 'cron');

		return self::reported(answer: $answer, flowId: $flowId, response: $response);
	}//end run()

	/**
	 * Report how the run ended, or why it did not start.
	 *
	 * @param array  $answer   The runner's `{status, data, reason?}`.
	 * @param string $flowId   The flow id.
	 * @param array  $response The response so far.
	 *
	 * @return array The response.
	 *
	 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	private static function reported(array $answer, string $flowId, array $response): array {
		$data = (array)($answer['data'] ?? []);

		if ((int)($answer['status'] ?? 0) === Http::STATUS_NOT_FOUND) {
			return self::noted(response: $response, level: 'WARNING', message: 'Flow not found: ' . $flowId);
		}

		if (array_key_exists('error', $data) === true) {
			$reason = (string)($answer['reason'] ?? $data['error']);

			return self::noted(response: $response, level: 'ERROR', message: 'Failed to run flow: ' . $reason);
		}

		$status = (string)($data['status'] ?? '');

		return self::noted(response: $response, level: self::levelFor(status: $status), message: 'Flow run ended with status: ' . $status);
	}//end reported()

	/**
	 * The response with a level and message recorded, the message also on the stack trace.
	 *
	 * @param array  $response The response so far.
	 * @param string $level    The log level.
	 * @param string $message  The message.
	 *
	 * @return array The response.
	 */
	private static function noted(array $response, string $level, string $message): array {
		$response['level'] = $level;
		$response['stackTrace'][] = $response['message'] = $message;

		return $response;

	}//end noted()

	/**
	 * The job_log level of a flow_run status.
	 *
	 * @param string $status The flow_run status.
	 *
	 * @return string SUCCESS, WARNING or ERROR.
	 */
	private static function levelFor(string $status): string {
		if ($status === 'dead_letter' || $status === 'suspended') {
			return 'WARNING';
		}

		if (in_array($status, self::ERROR_STATUSES, true) === true) {
			return 'ERROR';
		}

		return 'SUCCESS';
	}//end levelFor()
}//end class
