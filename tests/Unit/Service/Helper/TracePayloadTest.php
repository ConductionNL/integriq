<?php

/**
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Helper;

use DateTime;
use OCA\Integriq\Service\Helper\ExecutionTraceContext;
use OCA\Integriq\Service\Helper\TraceEnding;
use OCA\Integriq\Service\Helper\TracePayload;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * One execution trace saved as one object: the payload a finished trace is stored as.
 *
 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
 */
#[CoversClass(TracePayload::class)]
#[UsesClass(TraceEnding::class)]
final class TracePayloadTest extends TestCase {

	/**
	 * A trace context that answers the given start and span ids.
	 *
	 * @param string      $startedAt    When the trace started (ATOM).
	 * @param string|null $parentSpanId The parent span, when the caller sent one.
	 * @param string|null $otelTraceId  The inbound OpenTelemetry trace id, when sent.
	 *
	 * @return ExecutionTraceContext&Stub
	 */
	private function trace(string $startedAt, ?string $parentSpanId = null, ?string $otelTraceId = null): ExecutionTraceContext {
		$trace = $this->createStub(type: ExecutionTraceContext::class);
		$trace->method('getTraceId')->willReturn('trace-1');
		$trace->method('getEntryPoint')->willReturn('endpoint');
		$trace->method('getEntryPointId')->willReturn('ep-7');
		$trace->method('getSteps')->willReturn([['type' => 'call', 'status' => 'ok']]);
		$trace->method('getReplayOf')->willReturn('trace-0');
		$trace->method('isReplay')->willReturn(true);
		$trace->method('isDryRun')->willReturn(false);
		$trace->method('getTriggeredBy')->willReturn('alice');
		$trace->method('getStartedAt')->willReturn($startedAt);
		$trace->method('getStartedAtUs')->willReturn(1700000000000000);
		$trace->method('getParentSpanId')->willReturn($parentSpanId);
		$trace->method('getInboundOtelTraceId')->willReturn($otelTraceId);
		return $trace;
	}//end trace()

	/**
	 * The payload carries the trace's identity, steps and the ending's status and error.
	 *
	 * @return void
	 */
	public function testThePayloadCarriesTheTraceAndItsEnding(): void {
		$error   = ['message' => 'Upstream answered 502'];
		$payload = TracePayload::build(
			trace: $this->trace(startedAt: (new DateTime('-3 seconds'))->format(DateTime::ATOM)),
			ending: new TraceEnding(status: 'error', error: $error)
		);

		self::assertSame(expected: 'trace-1', actual: $payload['traceId']);
		self::assertSame(expected: 'endpoint', actual: $payload['entryPoint']);
		self::assertSame(expected: 'ep-7', actual: $payload['entryPointId']);
		self::assertSame(expected: 'error', actual: $payload['status']);
		self::assertSame(expected: $error, actual: $payload['error']);
		self::assertSame(expected: [['type' => 'call', 'status' => 'ok']], actual: $payload['steps']);
		self::assertSame(expected: 'trace-0', actual: $payload['replayOf']);
		self::assertTrue(condition: $payload['isReplay']);
		self::assertFalse(condition: $payload['dryRun']);
		self::assertSame(expected: 'alice', actual: $payload['triggeredBy']);
		self::assertSame(expected: 1700000000000000, actual: $payload['startedAtUs']);
	}//end testThePayloadCarriesTheTraceAndItsEnding()

	/**
	 * The duration runs from the start to now, in whole seconds as milliseconds.
	 *
	 * @return void
	 */
	public function testTheDurationRunsFromTheStartToNow(): void {
		$before  = (int)round(microtime(true) * 1000000);
		$payload = TracePayload::build(
			trace: $this->trace(startedAt: (new DateTime('-5 seconds'))->format(DateTime::ATOM)),
			ending: new TraceEnding(status: 'success')
		);

		self::assertGreaterThanOrEqual(minimum: 5000, actual: $payload['durationMs']);
		self::assertLessThanOrEqual(maximum: 7000, actual: $payload['durationMs']);
		self::assertSame(expected: 0, actual: $payload['durationMs'] % 1000);
		self::assertGreaterThanOrEqual(minimum: $before, actual: $payload['finishedAtUs']);
		self::assertNotFalse(condition: DateTime::createFromFormat(DateTime::ATOM, $payload['finishedAt']));
		self::assertNull(actual: $payload['error']);
	}//end testTheDurationRunsFromTheStartToNow()

	/**
	 * A start that cannot be read, or lies in the future, gives a duration of 0, never below.
	 *
	 * @return void
	 */
	public function testAnUnreadableOrFutureStartGivesNoNegativeDuration(): void {
		$unreadable = TracePayload::build(trace: $this->trace(startedAt: 'not a date'), ending: new TraceEnding(status: 'success'));
		self::assertSame(expected: 0, actual: $unreadable['durationMs']);
		self::assertSame(expected: 'not a date', actual: $unreadable['startedAt']);

		$future = TracePayload::build(
			trace: $this->trace(startedAt: (new DateTime('+1 hour'))->format(DateTime::ATOM)),
			ending: new TraceEnding(status: 'success')
		);
		self::assertSame(expected: 0, actual: $future['durationMs']);
	}//end testAnUnreadableOrFutureStartGivesNoNegativeDuration()

	/**
	 * The span ids are only written when the caller sent them.
	 *
	 * @return void
	 */
	public function testSpanIdsAreOnlyWrittenWhenSent(): void {
		$start   = (new DateTime())->format(DateTime::ATOM);
		$without = TracePayload::build(trace: $this->trace(startedAt: $start), ending: new TraceEnding(status: 'success'));
		self::assertArrayNotHasKey(key: 'parentSpanId', array: $without);
		self::assertArrayNotHasKey(key: 'otelTraceId', array: $without);

		$with = TracePayload::build(
			trace: $this->trace(startedAt: $start, parentSpanId: 'span-9', otelTraceId: 'otel-abc'),
			ending: new TraceEnding(status: 'success')
		);
		self::assertSame(expected: 'span-9', actual: $with['parentSpanId']);
		self::assertSame(expected: 'otel-abc', actual: $with['otelTraceId']);
	}//end testSpanIdsAreOnlyWrittenWhenSent()
}//end class
