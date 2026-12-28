<?php

/**
 * Integriq Replay Refused Exception.
 *
 * Raised when an execution trace cannot be replayed as a dry run: a `job` trace has no
 * side-effect-free mode, so it can only be replayed with `force: true`. The controller
 * maps it to HTTP 409.
 *
 * @category Exception
 * @package  OCA\Integriq\Exception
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
 * @spec openspec/specs/execution-trace/spec.md#requirement-dry-run-replay-performs-no-writes-req-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Exception;

use Exception;

/**
 * A replay the service refuses to run.
 *
 * @spec openspec/specs/execution-trace/spec.md#requirement-dry-run-replay-performs-no-writes-req-005
 */
class ReplayRefusedException extends Exception {
}//end class
