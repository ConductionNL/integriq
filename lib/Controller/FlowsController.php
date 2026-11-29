<?php

/**
 * Integriq Flows Controller.
 *
 * Bespoke, non-CRUD flow actions only — standard `flow` object CRUD goes
 * through OpenRegister's generic `/api/objects/integriq/flow/*`
 * routes (ADR-022; see `appinfo/routes.php`'s "Resource block intentionally
 * omitted" note and the `hydra-gate-redundant-controller` gate this
 * controller deliberately avoids tripping). This controller only adds the
 * manual "Run" trigger (flow-orchestration REQ-007d), following the exact
 * `JobsController::run()` / `SynchronizationsController::run()` precedent.
 *
 * @category Controller
 * @package  OCA\Integriq\Controller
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
 * @spec openspec/specs/flow-orchestration/spec.md#requirement-a-flow-runs-via-cron-endpoint-rule-event-or-manual-trigger-req-007
 */

declare(strict_types=1);

namespace OCA\Integriq\Controller;

use Exception;
use OCA\Integriq\Exception\EngineFlowRefusedException;
use OCA\Integriq\Exception\FlowRunException;
use OCA\Integriq\Service\ActionAuthServiceInterface;
use OCA\Integriq\Service\EngineFlowRunnerInterface;
use OCA\Integriq\Service\FlowRunnerServiceInterface;
use OCP\AppFramework\Controller;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\AppFramework\Http\Attribute\NoAdminRequired;
use OCP\AppFramework\Http\Attribute\NoCSRFRequired;
use OCP\AppFramework\Http\JSONResponse;
use OCP\AppFramework\OCS\OCSForbiddenException;
use OCP\IL10N;
use OCP\IRequest;
use OCP\IUserSession;

/**
 * Manual "Run" trigger for a `flow` (flow-orchestration REQ-007d).
 *
 * @SuppressWarnings(PHPMD.ShortVariable)
 * @SuppressWarnings(PHPMD.LongVariable)
 *
 * @spec openspec/specs/flow-orchestration/spec.md#requirement-a-flow-runs-via-cron-endpoint-rule-event-or-manual-trigger-req-007
 */
class FlowsController extends Controller {
	/**
	 * Constructor.
	 *
	 * @param string $appName The app id.
	 * @param IRequest $request The current request.
	 * @param EngineFlowRunnerInterface $engineFlowRunner Runs the flow on OpenRegister's flow engine.
	 * @param FlowRunnerServiceInterface $flowRunnerService Executes a legacy integriq flow's steps.
	 * @param ActionAuthServiceInterface $actionAuth ADR-023 action-matrix authorization gate.
	 * @param IUserSession $userSession The user session.
	 * @param IL10N $l The localization service.
	 */
	public function __construct(
		string $appName,
		IRequest $request,
		private readonly EngineFlowRunnerInterface $engineFlowRunner,
		private readonly FlowRunnerServiceInterface $flowRunnerService,
		private readonly ActionAuthServiceInterface $actionAuth,
		private readonly IUserSession $userSession,
		private readonly IL10N $l,
	) {
		parent::__construct(appName: $appName, request: $request);
	}//end __construct()

	/**
	 * Manually run a flow synchronously (flow-orchestration REQ-007d /
	 * TC-17). Returns the resulting `flow_run`'s status and (embedded)
	 * `flow_run_log` trail, mirroring `JobsController::run()`'s response
	 * shape.
	 *
	 * @param string $id The flow's OpenRegister id.
	 *
	 * @return JSONResponse The resulting flow_run, serialized.
	 *
	 * The flow runs on OpenRegister's flow engine first; an id the engine does
	 * not know falls back to the legacy integriq runner until that is retired.
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#requirement-a-flow-runs-via-cron-endpoint-rule-event-or-manual-trigger-req-007
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	#[NoAdminRequired]
	#[NoCSRFRequired]
	public function run(string $id): JSONResponse {
		$user = $this->userSession->getUser();
		if ($user === null) {
			return new JSONResponse(['error' => $this->l->t('Not authenticated')], Http::STATUS_UNAUTHORIZED);
		}

		try {
			$this->actionAuth->requireAction(user: $user, action: 'flow.run');
		} catch (OCSForbiddenException $e) {
			return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_FORBIDDEN);
		}

		try {
			$engineRun = $this->engineFlowRunner->runManually(flowId: $id, context: ['triggerSource' => 'manual']);
		} catch (EngineFlowRefusedException $e) {
			return new JSONResponse(['error' => $e->getMessage()], $e->getHttpStatus());
		}

		if ($engineRun !== null) {
			return $this->runResponse(resultData: $engineRun);
		}

		return $this->runLegacy(id: $id);
	}//end run()

	/**
	 * Run a legacy integriq `flow` object, for an id OpenRegister's engine does not know.
	 *
	 * Transitional: callers still holding an integriq flow id keep working
	 * until FlowRunnerService is retired (retire-integriq-flow-schema task 3).
	 *
	 * @param string $id The integriq flow object's id.
	 *
	 * @return JSONResponse The resulting flow_run, serialized.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	private function runLegacy(string $id): JSONResponse {
		try {
			$flow = $this->flowRunnerService->findFlow(id: $id);
		} catch (DoesNotExistException $e) {
			return new JSONResponse(['error' => $this->l->t('Flow not found')], Http::STATUS_NOT_FOUND);
		}

		try {
			$flowRun = $this->flowRunnerService->run(flow: $flow, triggerSource: 'manual');
		} catch (Exception $e) {
			// FlowRunException (a fatal flow-definition error, e.g. duplicate
			// step order) maps to 422; any other unexpected failure maps to 500.
			if ($e instanceof FlowRunException) {
				return new JSONResponse(['error' => $e->getMessage()], Http::STATUS_UNPROCESSABLE_ENTITY);
			}

			return new JSONResponse(['error' => $this->l->t('Failed to run flow: %s', [$e->getMessage()])], Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return $this->runResponse(resultData: $flowRun->jsonSerialize());
	}//end runLegacy()

	/**
	 * Answer a finished run: 500 when it ended failed, stopped or dead-lettered.
	 *
	 * @param array $resultData The serialised run.
	 *
	 * @return JSONResponse
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	private function runResponse(array $resultData): JSONResponse {
		$status = (string)($resultData['status'] ?? '');
		if ($status === 'failed' || $status === 'stopped' || $status === 'dead_letter') {
			return new JSONResponse($resultData, Http::STATUS_INTERNAL_SERVER_ERROR);
		}

		return new JSONResponse($resultData);
	}//end runResponse()
}//end class
