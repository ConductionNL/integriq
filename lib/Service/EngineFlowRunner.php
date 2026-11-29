<?php

/**
 * Integriq Engine Flow Runner.
 *
 * Starts a run on OpenRegister's flow engine for Integriq's callers
 * (retire-integriq-flow-schema task 3). OpenRegister's flow builder is the
 * only flow editor (decision 29 Nov 2026), so a flow Integriq runs is an
 * OpenRegister flow: this service resolves it through OpenRegister's
 * `FlowService` and lets the engine do the rest, owner check and published
 * version included.
 *
 * The engine is referenced by NAME only (the `EngineSignalService` idiom), so
 * Integriq keeps loading against an OpenRegister without the flow engine; the
 * runner then answers "no such flow" and the caller falls back.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\Integriq\Exception\EngineFlowRefusedException;
use OCA\Integriq\Exception\FlowRunException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Runs OpenRegister flows through `FlowService::run()`.
 *
 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
 */
class EngineFlowRunner implements EngineFlowRunnerInterface {

	/**
	 * OpenRegister's flow service, by name.
	 *
	 * @var string
	 */
	public const FLOW_SERVICE_CLASS = 'OCA\\OpenRegister\\Service\\Flow\\FlowService';

	/**
	 * The engine's trigger for a person pressing Run (`Flow::TRIGGER_MANUAL`).
	 *
	 * A manual run needs a published version; the draft exception is the
	 * editor's own test run, which OpenRegister's flow page offers itself.
	 *
	 * @var string
	 */
	public const TRIGGER_MANUAL = 'manual';

	/**
	 * Engine refusals by class or interface name, with the HTTP status each answers.
	 *
	 * The same statuses OpenRegister's own `FlowController::run()` answers: the
	 * caller may not run the flow (403); the flow cannot run as it stands, unpublished
	 * or with a dead end (409); nobody is named to run it as (422).
	 *
	 * @var array<string, integer>
	 */
	private const REFUSALS = [
		'OCA\\OpenRegister\\Exception\\FlowRunRefused' => Http::STATUS_FORBIDDEN,
		'OCA\\OpenRegister\\Service\\Flow\\FlowLifecycleRefusedInterface' => Http::STATUS_CONFLICT,
		'OCA\\OpenRegister\\Service\\Flow\\FlowDeadEndInterface' => Http::STATUS_CONFLICT,
		'OCA\\OpenRegister\\Service\\Flow\\FlowUnattributed' => Http::STATUS_UNPROCESSABLE_ENTITY,
	];

	/**
	 * Constructor.
	 *
	 * @param ContainerInterface         $container     App container OpenRegister's flow service is resolved from.
	 * @param FlowRunnerServiceInterface $legacyRunner  Runs a legacy integriq `flow` object, until it is retired.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly FlowRunnerServiceInterface $legacyRunner,
	) {

	}//end __construct()

	/**
	 * Run an OpenRegister flow as the signed-in user, inline, and answer the finished run.
	 *
	 * An id OpenRegister's engine does not know is run as a legacy integriq
	 * `flow` object (transitional, until `FlowRunnerService` is retired).
	 *
	 * @param string $flowId  The OpenRegister flow uuid.
	 * @param array  $context Run-level metadata handed to the engine (`context`).
	 *
	 * @return array The serialised run.
	 *
	 * @throws EngineFlowRefusedException When the engine refuses the run.
	 * @throws DoesNotExistException When neither the engine nor integriq has the flow.
	 * @throws FlowRunException When a legacy flow's definition cannot run.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function runManually(string $flowId, array $context = []): array {
		$engineRun = $this->runOnEngine(flowId: $flowId, context: $context);
		if ($engineRun !== null) {
			return $engineRun;
		}

		$flow = $this->legacyRunner->findFlow(id: $flowId);

		return (array)$this->legacyRunner->run(flow: $flow, triggerSource: self::TRIGGER_MANUAL)->jsonSerialize();

	}//end runManually()

	/**
	 * Run the flow on OpenRegister's engine, inline, as the manual trigger.
	 *
	 * @param string $flowId  The OpenRegister flow uuid.
	 * @param array  $context Run-level metadata handed to the engine.
	 *
	 * @return array|null The serialised run, or null when OpenRegister has no such flow (or no engine).
	 *
	 * @throws EngineFlowRefusedException When the engine refuses the run.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	private function runOnEngine(string $flowId, array $context): ?array {
		$flows = $this->flowService();
		if ($flows === null || trim($flowId) === '') {
			return null;
		}

		try {
			$run = $flows->run(
				uuid: $flowId,
				subject: [],
				context: $context,
				sync: true,
				trigger: self::TRIGGER_MANUAL
			);
		} catch (DoesNotExistException $e) {
			return null;
		} catch (Throwable $e) {
			throw $this->refusalFor(error: $e);
		}

		return (array)$run->jsonSerialize();

	}//end runOnEngine()

	/**
	 * OpenRegister's flow service, or null where this OpenRegister has none.
	 *
	 * @return object|null
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	private function flowService(): ?object {
		if (class_exists(self::FLOW_SERVICE_CLASS) === false) {
			return null;
		}

		try {
			$service = $this->container->get(self::FLOW_SERVICE_CLASS);
		} catch (Throwable $e) {
			return null;
		}

		if (is_object($service) === false) {
			return null;
		}

		return $service;

	}//end flowService()

	/**
	 * Translate an engine exception into a refusal with its HTTP status.
	 *
	 * An exception the engine does not document as a refusal is a fault, and
	 * answers 500 with its message rather than being dressed up as one.
	 *
	 * @param Throwable $error What the engine threw.
	 *
	 * @return EngineFlowRefusedException
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	private function refusalFor(Throwable $error): EngineFlowRefusedException {
		foreach (self::REFUSALS as $type => $status) {
			if (is_a($error, $type) === true) {
				return new EngineFlowRefusedException(message: $error->getMessage(), httpStatus: $status, previous: $error);
			}
		}

		return new EngineFlowRefusedException(
			message: $error->getMessage(),
			httpStatus: Http::STATUS_INTERNAL_SERVER_ERROR,
			previous: $error
		);

	}//end refusalFor()
}//end class
