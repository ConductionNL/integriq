<?php

/**
 * Integriq ScriptRunnerInterface.
 *
 * The flow-code-runner ExApp as a script rule reaches it: one signed POST /run per run.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Script
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/sandboxed-tenant-scripts/specs/rule-pipeline/spec.md#requirement-a-script-rule-runs-in-the-isolated-runner-req-gtp-004
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Script;

/**
 * Runs a script in the `flow-code-runner` ExApp, never in Nextcloud.
 */
interface ScriptRunnerInterface {
	/**
	 * The ExApp id of the runner, named in every refusal about its absence.
	 */
	public const APP_ID = 'flow-code-runner';

	/**
	 * Whether the runner is installed, enabled and answers its health check.
	 *
	 * @return bool Whether script rules can run.
	 */
	public function isAvailable(): bool;

	/**
	 * Send one `POST /run` body and return the decoded answer.
	 *
	 * @param array<string, mixed> $request `{source, mode, items, limits}`.
	 *
	 * @return array<string, mixed> `{items, logs, durationMs}`.
	 *
	 * @throws ScriptRunFailedException When the runner is absent, refuses, or the script fails.
	 */
	public function run(array $request): array;
}//end interface
