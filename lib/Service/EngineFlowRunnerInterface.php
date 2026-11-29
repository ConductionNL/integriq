<?php

/**
 * Contract of the EngineFlowRunner.
 *
 * @category Contract
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\Integriq\Exception\EngineFlowRefusedException;
use OCA\Integriq\Exception\FlowRunException;
use OCP\AppFramework\Db\DoesNotExistException;

/**
 * Running a flow on OpenRegister's flow engine, as Integriq's callers ask it.
 */
interface EngineFlowRunnerInterface {
	/**
	 * Run an OpenRegister flow as the signed-in user, inline, and answer the finished run.
	 *
	 * An id OpenRegister's engine does not know runs as a legacy integriq `flow`
	 * object, until `FlowRunnerService` is retired.
	 *
	 * @param string $flowId  The OpenRegister flow uuid.
	 * @param array  $context Run-level metadata handed to the engine (`context`).
	 *
	 * @return array The serialised run.
	 *
	 * @throws EngineFlowRefusedException When the engine refuses the run; carries the HTTP status.
	 * @throws DoesNotExistException When neither the engine nor integriq has the flow.
	 * @throws FlowRunException When a legacy flow's definition cannot run.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function runManually(string $flowId, array $context = []): array;
}//end interface
