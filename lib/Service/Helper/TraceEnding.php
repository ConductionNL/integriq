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
	 * The end of a whole execution.
	 *
	 * @var string
	 */
	public const FINAL = 'final';

	/**
	 * The end of an approval-resume continuation, which updates the suspended trace.
	 *
	 * @var string
	 */
	public const RESUME = 'resume';

	/**
	 * Constructor.
	 *
	 * @param string     $status success|failed|short_circuited|running.
	 * @param array|null $error  Terminal error {message, ruleType, ruleName}, when applicable.
	 * @param string     $kind   FINAL, or RESUME for an approval-resume continuation.
	 */
	public function __construct(
		public readonly string $status,
		public readonly ?array $error = null,
		public readonly string $kind = self::FINAL,
	) {

	}//end __construct()

	/**
	 * The kind for an execution that is, or is not, an approval resume.
	 *
	 * @param boolean $resume Whether the execution is an approval-resume continuation.
	 *
	 * @return string RESUME or FINAL.
	 *
	 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
	 */
	public static function kindOf(bool $resume): string {
		if ($resume === true) {
			return self::RESUME;
		}

		return self::FINAL;

	}//end kindOf()

	/**
	 * Whether this ends an approval-resume continuation.
	 *
	 * @return boolean True for a resume.
	 *
	 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
	 */
	public function isResume(): bool {
		return $this->kind === self::RESUME;

	}//end isResume()
}//end class
