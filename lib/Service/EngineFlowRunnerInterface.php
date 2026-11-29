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

/**
 * Running a flow on OpenRegister's flow engine, as Integriq's callers ask it.
 */
interface EngineFlowRunnerInterface {
	/**
	 * Run an OpenRegister flow as the signed-in user, inline, and answer the finished run.
	 *
	 * @param string $flowId  The OpenRegister flow uuid.
	 * @param array  $context Run-level metadata handed to the engine (`context`).
	 *
	 * @return array|null The serialised run, or null when OpenRegister has no such flow
	 *                    (or no flow engine at all), so the caller can fall back.
	 *
	 * @throws EngineFlowRefusedException When the engine refuses the run; carries the HTTP status.
	 *
	 * @spec openspec/changes/retire-integriq-flow-schema/tasks.md#3-retire-the-runner
	 */
	public function runManually(string $flowId, array $context = []): ?array;
}//end interface
