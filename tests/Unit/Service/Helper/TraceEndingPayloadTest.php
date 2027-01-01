<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Service\Helper;

use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Helper\TraceEnding;
use OCA\Integriq\Service\Helper\TracePayload;
use PHPUnit\Framework\TestCase;

/**
 * How a trace ended, and the payload stored for it.
 *
 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md
 */
final class TraceEndingPayloadTest extends TestCase {

	/**
	 * Only a RESUME kind is a resume; kindOf() maps the flag onto the kinds.
	 *
	 * @return void
	 */
	public function testOnlyAResumeKindIsAResume(): void {
		$this->assertFalse((new TraceEnding(status: 'success'))->isResume());
		$this->assertTrue((new TraceEnding(status: 'success', kind: TraceEnding::RESUME))->isResume());
		$this->assertSame(TraceEnding::RESUME, TraceEnding::kindOf(resume: true));
		$this->assertSame(TraceEnding::FINAL, TraceEnding::kindOf(resume: false));
	}//end testOnlyAResumeKindIsAResume()

	/**
	 * The payload carries the context, the ending and the timings, and the
	 * span ids only when the caller sent them.
	 *
	 * @return void
	 */
	public function testThePayloadCarriesTheContextAndTheEnding(): void {
		$trace = new ExecutionTraceContext(entryPoint: 'endpoint', entryPointId: 'ep-1', traceId: 'trace-p', triggeredBy: 'http');
		$trace->addStep(type: 'call', name: 'GET /x', status: 'success', detail: []);
		$error = ['message' => 'boom', 'ruleType' => null, 'ruleName' => null];

		$payload = TracePayload::build(trace: $trace, ending: new TraceEnding(status: 'failed', error: $error));

		$this->assertSame('trace-p', $payload['traceId']);
		$this->assertSame('ep-1', $payload['entryPointId']);
		$this->assertSame('failed', $payload['status']);
		$this->assertSame($error, $payload['error']);
		$this->assertSame(['GET /x'], array_column($payload['steps'], 'name'));
		$this->assertSame($trace->getStartedAt(), $payload['startedAt']);
		$this->assertGreaterThanOrEqual($payload['startedAtUs'], $payload['finishedAtUs']);
		$this->assertGreaterThanOrEqual(0, $payload['durationMs']);
		$this->assertArrayNotHasKey('parentSpanId', $payload);
		$this->assertArrayNotHasKey('otelTraceId', $payload);

		$trace->setParentSpanId('00f067aa0ba902b7');
		$withSpan = TracePayload::build(trace: $trace, ending: new TraceEnding(status: 'success'));
		$this->assertSame('00f067aa0ba902b7', $withSpan['parentSpanId']);
	}//end testThePayloadCarriesTheContextAndTheEnding()
}//end class
