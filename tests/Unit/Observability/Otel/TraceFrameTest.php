<?php

/**
 * Integriq — TraceFrame tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Observability\Otel
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Observability\Otel;

use Error;
use OCA\Integriq\Observability\Otel\TraceFrame;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A trace frame keeps its ids and start, and counts dropped steps from zero.
 *
 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-a-persisted-trace-is-exported-as-opentelemetry-spans-req-otel-001
 */
#[CoversClass(TraceFrame::class)]
final class TraceFrameTest extends TestCase {

	/**
	 * The ids and the root start are the ones the frame was made with, and no step is dropped yet.
	 *
	 * @return void
	 */
	public function testItKeepsTheIdsAndStartsWithNoDroppedSteps(): void {
		$frame = new TraceFrame(traceId: 'trace-1', traceHex: '4bf92f3577b34da6a3ce929d0e0e4736', rootSpanId: '00f067aa0ba902b7', rootStart: 1767052800000000000);

		$this->assertSame(expected: 'trace-1', actual: $frame->traceId);
		$this->assertSame(expected: '4bf92f3577b34da6a3ce929d0e0e4736', actual: $frame->traceHex);
		$this->assertSame(expected: '00f067aa0ba902b7', actual: $frame->rootSpanId);
		$this->assertSame(expected: 1767052800000000000, actual: $frame->rootStart);
		$this->assertSame(expected: 0, actual: $frame->droppedSteps);
	}//end testItKeepsTheIdsAndStartsWithNoDroppedSteps()

	/**
	 * The dropped-step count can grow while the spans are built; the ids cannot change.
	 *
	 * @return void
	 */
	public function testOnlyTheDroppedStepCountChanges(): void {
		$frame = new TraceFrame(traceId: 'trace-1', traceHex: 'aa', rootSpanId: 'bb', rootStart: 1);
		$frame->droppedSteps++;
		$frame->droppedSteps++;

		$this->assertSame(expected: 2, actual: $frame->droppedSteps);

		$this->expectException(exception: Error::class);
		$frame->traceId = 'trace-2';
	}//end testOnlyTheDroppedStepCountChanges()
}//end class
