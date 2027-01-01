<?php

/**
 * Integriq TracePayload.
 *
 * Builds the stored form of an execution trace: the same payload whether it
 * is written in the request or queued for a background job.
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

use DateTime;

/**
 * The execution_trace payload of a trace and how it ended.
 *
 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
 */
final class TracePayload {

	/**
	 * Build the stored form of a trace.
	 *
	 * @param ExecutionTraceContext $trace  The assembled context.
	 * @param TraceEnding           $ending How the execution ended.
	 *
	 * @return array<string, mixed> The execution_trace object payload.
	 *
	 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
	 */
	public static function build(ExecutionTraceContext $trace, TraceEnding $ending): array {
		$payload = [
			'traceId' => $trace->getTraceId(),
			'entryPoint' => $trace->getEntryPoint(),
			'entryPointId' => $trace->getEntryPointId(),
			'status' => $ending->status,
			'steps' => $trace->getSteps(),
			'error' => $ending->error,
			'replayOf' => $trace->getReplayOf(),
			'isReplay' => $trace->isReplay(),
			'dryRun' => $trace->isDryRun(),
			'triggeredBy' => $trace->getTriggeredBy(),
		];

		return array_merge($payload, self::timingsOf(trace: $trace), self::spanIdsOf(trace: $trace));

	}//end build()

	/**
	 * The start, end and duration of a trace, ending now.
	 *
	 * @param ExecutionTraceContext $trace The assembled context.
	 *
	 * @return array<string, mixed> The timing fields of the payload.
	 */
	private static function timingsOf(ExecutionTraceContext $trace): array {
		$now = new DateTime();
		$startedAtTs = strtotime($trace->getStartedAt());
		if ($startedAtTs === false) {
			$startedAtTs = $now->getTimestamp();
		}

		return [
			'startedAt' => $trace->getStartedAt(),
			'finishedAt' => $now->format(DateTime::ATOM),
			'durationMs' => max(0, ($now->getTimestamp() - $startedAtTs)) * 1000,
			'startedAtUs' => $trace->getStartedAtUs(),
			'finishedAtUs' => (int)round(microtime(true) * 1000000),
		];

	}//end timingsOf()

	/**
	 * The caller's span ids, each only when the caller sent one: the schema
	 * types them as hex strings, not null (REQ-OTEL-004).
	 *
	 * @param ExecutionTraceContext $trace The assembled context.
	 *
	 * @return array<string, string> parentSpanId and otelTraceId, when known.
	 */
	private static function spanIdsOf(ExecutionTraceContext $trace): array {
		$ids = [];
		if ($trace->getParentSpanId() !== null) {
			$ids['parentSpanId'] = $trace->getParentSpanId();
		}

		if ($trace->getInboundOtelTraceId() !== null) {
			$ids['otelTraceId'] = $trace->getInboundOtelTraceId();
		}

		return $ids;

	}//end spanIdsOf()
}//end class
