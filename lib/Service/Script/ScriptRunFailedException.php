<?php

/**
 * Integriq ScriptRunFailedException.
 *
 * A script rule that could not run, or failed inside the runner.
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
 * @spec openspec/changes/sandboxed-tenant-scripts/specs/rule-pipeline/spec.md#requirement-a-script-that-exceeds-a-limit-fails-the-request-req-gtp-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Script;

use RuntimeException;

/**
 * Thrown when the runner is absent, refuses the call, or the script fails.
 */
final class ScriptRunFailedException extends RuntimeException {
}//end class
