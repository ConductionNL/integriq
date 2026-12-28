<?php

/**
 * What callers outside the Service component ask of EngineFlowRunner.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Contract
 * @package  OCA\Integriq\Service
 * @author   Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

/**
 * Running a flow on OpenRegister's flow engine for the Flows page's Run action.
 */
interface EngineFlowRunnerInterface {
	/**
	 * OpenRegister's flow service, by name.
	 *
	 * @var string
	 */
	public const FLOW_SERVICE_CLASS = 'OCA\\OpenRegister\\Service\\Flow\\FlowService';

	/**
	 * Run a flow as the signed-in user, inline, and answer the finished run with its HTTP status.
	 *
	 * An id OpenRegister's engine does not know answers 404; an OpenRegister
	 * without the engine answers 503. Engine refusals keep their
	 * meaning: 403 not the caller's to run, 409 unpublished or a dead end,
	 * 422 nobody to run it as; a run that ended failed, stopped or
	 * dead-lettered answers 500 with the run.
	 *
	 * @param string $flowId  The OpenRegister flow uuid.
	 * @param array  $context Run-level metadata handed to the engine (`context`).
	 *
	 * @return array{status: int, data: array, reason?: string} The HTTP status and the body: the run, or `error`.
	 *
	 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function runManually(string $flowId, array $context = []): array;

	/**
	 * Run a flow as the session user for one of Integriq's own paths (a job, ...), as runManually() does.
	 *
	 * The engine decides whether the session user may run it; with no session
	 * user it refuses (ADR-099), which a caller reports rather than retries.
	 *
	 * @param string $flowId        The OpenRegister flow uuid.
	 * @param string $triggerSource Which Integriq path asked: `manual`, `cron`, `endpoint`, ...
	 * @param array  $context       Run-level metadata handed to the engine (`context`).
	 * @param array  $subject       What the run is about: an endpoint's request data, ...
	 *
	 * @return array{status: int, data: array, reason?: string} The HTTP status, the body and, on a
	 *                                                           failure, the untranslated reason.
	 *
	 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function run(string $flowId, string $triggerSource, array $context = [], array $subject = []): array;

	/**
	 * Run a flow as the user an administrator named for a path without a session user of its own.
	 *
	 * An event subscription's `flow` action names that user in `action.runAs`.
	 * No user named, or one that does not exist, answers 422 without asking the
	 * engine; otherwise the run answers as run() does. No system context.
	 *
	 * @param string $flowId        The OpenRegister flow uuid.
	 * @param string $triggerSource Which Integriq path asked: `event`, ...
	 * @param string $runAs         The uid an administrator set for this path.
	 * @param array  $subject       What the run is about: the event's payload.
	 *
	 * @return array{status: int, data: array, reason?: string}
	 *
	 * @spec openspec/changes/archive/2026-12-07-retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function runAsUser(string $flowId, string $triggerSource, string $runAs, array $subject = []): array;
}//end interface
