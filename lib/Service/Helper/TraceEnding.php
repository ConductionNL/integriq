<?php

/**
 * Integriq TraceEnding.
 *
 * How one traced execution ended: its status, its terminal error and whether
 * it is the approval-resume continuation.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Helper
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
 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Helper;

/**
 * The end of a traced execution, as the trace stores it.
 *
 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
 */
final class TraceEnding {

	/**
	 * Constructor.
	 *
	 * @param string     $status success|failed|short_circuited|running.
	 * @param array|null $error  Terminal error {message, ruleType, ruleName}, when applicable.
	 * @param boolean    $resume Whether this ends an approval-resume continuation.
	 */
	public function __construct(
		public readonly string $status,
		public readonly ?array $error = null,
		public readonly bool $resume = false,
	) {

	}//end __construct()
}//end class
