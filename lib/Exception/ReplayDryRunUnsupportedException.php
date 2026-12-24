<?php

/**
 * A dry-run replay was asked for an entry point that cannot run without writing.
 *
 * @category Exception
 * @package  OCA\Integriq\Exception
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git-id>
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/execution-trace/spec.md#requirement-dry-run-replay-performs-no-writes-req-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Exception;

use Exception;

/**
 * Raised before anything is dispatched or persisted, so a refused dry run
 * leaves no trace and no side effect behind.
 *
 * @spec openspec/specs/execution-trace/spec.md#requirement-dry-run-replay-performs-no-writes-req-005
 */
class ReplayDryRunUnsupportedException extends Exception {

	/**
	 * Constructor.
	 *
	 * @param string $entryPoint The entry point of the trace that was to be replayed.
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-dry-run-replay-performs-no-writes-req-005
	 */
	public function __construct(
		private readonly string $entryPoint,
	) {
		parent::__construct(
			message: sprintf('A %s trace cannot be replayed as a dry run; replay it with force to run it for real.', $entryPoint)
		);
	}//end __construct()

	/**
	 * The entry point of the trace that was to be replayed.
	 *
	 * @return string The entry point.
	 *
	 * @spec openspec/specs/execution-trace/spec.md#requirement-dry-run-replay-performs-no-writes-req-005
	 */
	public function getEntryPoint(): string {
		return $this->entryPoint;
	}//end getEntryPoint()
}//end class
