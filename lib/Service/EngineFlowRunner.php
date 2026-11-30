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

use OCA\Integriq\Exception\FlowRunException;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Http;
use OCP\IL10N;
use Psr\Container\ContainerInterface;
use Throwable;

/**
 * Runs OpenRegister flows through `FlowService::run()`, and answers the run with its HTTP status.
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
	 * Run statuses that mean the flow itself failed: answered as a 500.
	 *
	 * @var string[]
	 */
	private const FAILED_STATUSES = ['failed', 'stopped', 'dead_letter'];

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
	 * @param ContainerInterface         $container    App container OpenRegister's flow service is resolved from.
	 * @param FlowRunnerServiceInterface $legacyRunner Runs a legacy integriq `flow` object, until it is retired.
	 * @param IL10N                      $l10n         Translates the answers integriq words itself.
	 * @param ActingUser                 $actingUser   Runs a flow as the user an administrator named for it.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function __construct(
		private readonly ContainerInterface $container,
		private readonly FlowRunnerServiceInterface $legacyRunner,
		private readonly IL10N $l10n,
		private readonly ActingUser $actingUser,
	) {

	}//end __construct()

	/**
	 * Run a flow as the signed-in user, inline, and answer the finished run with its HTTP status.
	 *
	 * @param string $flowId  The OpenRegister flow uuid.
	 * @param array  $context Run-level metadata handed to the engine (`context`).
	 *
	 * @return array{status: int, data: array, reason?: string}
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function runManually(string $flowId, array $context = []): array {
		return $this->run(flowId: $flowId, triggerSource: self::TRIGGER_MANUAL, context: $context);

	}//end runManually()

	/**
	 * Run a flow as the session user, inline, and answer the finished run with its HTTP status.
	 *
	 * The flow runs on OpenRegister's engine as the session's user: a person
	 * pressing Run, or the user a job runs as. The engine's own rules decide
	 * whether that user may (ADR-099: no session, no run). `$triggerSource`
	 * says which Integriq path asked and rides along in the run's context. An
	 * id the engine does not know is run as a legacy integriq `flow` object
	 * (transitional, until `FlowRunnerService` is retired).
	 *
	 * @param string $flowId        The OpenRegister flow uuid.
	 * @param string $triggerSource Which Integriq path asked: `manual`, `cron`, ...
	 * @param array  $context       Run-level metadata handed to the engine (`context`).
	 * @param array  $subject       What the run is about: an event's payload, an endpoint's request data.
	 *
	 * @return array{status: int, data: array, reason?: string} The HTTP status, the body (the run, or
	 *                                                           `error`) and, on a failure, the untranslated reason.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function run(string $flowId, string $triggerSource, array $context = [], array $subject = []): array {
		$flows = $this->flowService();
		if ($flows === null || trim($flowId) === '') {
			return $this->runLegacy(flowId: $flowId, triggerSource: $triggerSource, input: $subject);
		}

		try {
			$run = $flows->run(
				uuid: $flowId,
				subject: $subject,
				context: array_merge($context, ['triggerSource' => $triggerSource]),
				sync: true,
				trigger: self::TRIGGER_MANUAL
			);
		} catch (DoesNotExistException $e) {
			return $this->runLegacy(flowId: $flowId, triggerSource: $triggerSource, input: $subject);
		} catch (Throwable $e) {
			return [
				'status' => $this->refusalStatus(error: $e),
				'data' => ['error' => $e->getMessage()],
				'reason' => $e->getMessage(),
			];
		}

		return $this->finished(run: (array)$run->jsonSerialize());

	}//end run()

	/**
	 * Run a flow as the user an administrator named for it, as run() does.
	 *
	 * For a path that has no session user of its own: an event subscription's
	 * `flow` action (decision 30 Nov 2026, retire-integriq-flow-schema 3.2,
	 * option (b)). The flow runs as that user, so the engine's owner check and
	 * that user's rights apply; there is no system context. No user named, or
	 * one that does not exist, refuses the run (422) before the engine is asked.
	 * The prior identity is restored afterwards.
	 *
	 * @param string $flowId        The OpenRegister flow uuid (or a legacy integriq flow id).
	 * @param string $triggerSource Which Integriq path asked: `event`, ...
	 * @param string $runAs         The uid an administrator set for this path.
	 * @param array  $subject       What the run is about: the event's payload.
	 * @param array  $context       Run-level metadata handed to the engine (`context`).
	 *
	 * @return array{status: int, data: array, reason?: string}
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function runAsUser(string $flowId, string $triggerSource, string $runAs, array $subject = [], array $context = []): array {
		if (trim($runAs) === '') {
			$reason = 'No user to run the flow as: an administrator sets runAs';
			return [
				'status' => Http::STATUS_UNPROCESSABLE_ENTITY,
				'data' => ['error' => $this->l10n->t('No user to run the flow as: an administrator sets runAs')],
				'reason' => $reason,
			];
		}

		$user = $this->actingUser->find(userId: $runAs);
		if ($user === null) {
			return [
				'status' => Http::STATUS_UNPROCESSABLE_ENTITY,
				'data' => ['error' => $this->l10n->t('The user %s to run the flow as does not exist', [$runAs])],
				'reason' => 'The user ' . $runAs . ' to run the flow as does not exist',
			];
		}

		return $this->actingUser->runAs(
			user: $user,
			work: fn (): array => $this->run(flowId: $flowId, triggerSource: $triggerSource, context: $context, subject: $subject)
		);

	}//end runAsUser()

	/**
	 * Run a legacy integriq `flow` object of this id.
	 *
	 * @param string $flowId        The integriq flow object's id.
	 * @param string $triggerSource Which Integriq path asked.
	 * @param array  $input         The run's initial input.
	 *
	 * @return array{status: int, data: array, reason?: string}
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	private function runLegacy(string $flowId, string $triggerSource, array $input = []): array {
		try {
			$flow = $this->legacyRunner->findFlow(id: $flowId);
			$run = $this->legacyRunner->run(flow: $flow, input: $input, triggerSource: $triggerSource);
		} catch (DoesNotExistException $e) {
			return ['status' => Http::STATUS_NOT_FOUND, 'data' => ['error' => $this->l10n->t('Flow not found')]];
		} catch (FlowRunException $e) {
			// A fatal flow-definition error, e.g. duplicate step order.
			return ['status' => Http::STATUS_UNPROCESSABLE_ENTITY, 'data' => ['error' => $e->getMessage()], 'reason' => $e->getMessage()];
		} catch (Throwable $e) {
			return [
				'status' => Http::STATUS_INTERNAL_SERVER_ERROR,
				'data' => ['error' => $this->l10n->t('Failed to run flow: %s', [$e->getMessage()])],
				'reason' => $e->getMessage(),
			];
		}

		return $this->finished(run: (array)$run->jsonSerialize());

	}//end runLegacy()

	/**
	 * Answer a finished run: 500 when it ended failed, stopped or dead-lettered, else 200.
	 *
	 * @param array $run The serialised run.
	 *
	 * @return array{status: int, data: array}
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	private function finished(array $run): array {
		$status = Http::STATUS_OK;
		if (in_array((string)($run['status'] ?? ''), self::FAILED_STATUSES, true) === true) {
			$status = Http::STATUS_INTERNAL_SERVER_ERROR;
		}

		return ['status' => $status, 'data' => $run];

	}//end finished()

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
	 * The HTTP status an engine exception answers.
	 *
	 * An exception the engine does not document as a refusal is a fault, and
	 * answers 500 with its message rather than being dressed up as one.
	 *
	 * @param Throwable $error What the engine threw.
	 *
	 * @return integer
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	private function refusalStatus(Throwable $error): int {
		foreach (self::REFUSALS as $type => $status) {
			if (is_a($error, $type) === true) {
				return $status;
			}
		}

		return Http::STATUS_INTERNAL_SERVER_ERROR;

	}//end refusalStatus()
}//end class
