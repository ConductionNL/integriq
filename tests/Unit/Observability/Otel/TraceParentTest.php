<?php

/**
 * A W3C traceparent header is parsed into a trace id and parent span id, and formatted back.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Observability\Otel
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-17-observability-opentelemetry-export/specs/execution-trace/spec.md#requirement-trace-context-travels-in-and-out-as-w3c-traceparent-req-otel-004
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Observability\Otel;

use OCA\Integriq\Observability\Otel\TraceParent;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Parsing and formatting of the traceparent header.
 */
#[CoversClass(TraceParent::class)]
final class TraceParentTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	public function testAValidHeaderGivesAUuidTraceIdAndTheParentSpan(): void {
		$parsed = (new TraceParent())->parse(header: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01');

		$this->assertSame(
			expected: ['traceId' => '4bf92f35-77b3-4da6-a3ce-929d0e0e4736', 'parentSpanId' => '00f067aa0ba902b7'],
			actual: $parsed
		);
	}//end testAValidHeaderGivesAUuidTraceIdAndTheParentSpan()

	public function testTheHeaderIsReadCaseInsensitivelyAndTrimmed(): void {
		$parsed = (new TraceParent())->parse(header: '  00-4BF92F3577B34DA6A3CE929D0E0E4736-00F067AA0BA902B7-00 ');

		$this->assertSame(expected: '00f067aa0ba902b7', actual: $parsed['parentSpanId']);
	}//end testTheHeaderIsReadCaseInsensitivelyAndTrimmed()

	/**
	 * Headers that must not be accepted.
	 *
	 * @return array<string, array{0: string|null}>
	 */
	public static function invalidHeaders(): array {
		return [
			'null' => [null],
			'empty' => [''],
			'wrong version' => ['01-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01'],
			'short trace id' => ['00-4bf92f3577b34da6a3ce929d0e0e47-00f067aa0ba902b7-01'],
			'non hex span' => ['00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902bz-01'],
			'all zero trace id' => ['00-00000000000000000000000000000000-00f067aa0ba902b7-01'],
			'all zero span id' => ['00-4bf92f3577b34da6a3ce929d0e0e4736-0000000000000000-01'],
		];
	}//end invalidHeaders()

	#[\PHPUnit\Framework\Attributes\DataProvider('invalidHeaders')]
	public function testAMalformedOrZeroedHeaderIsRejected(?string $header): void {
		$this->assertNull(actual: (new TraceParent())->parse(header: $header));
	}//end testAMalformedOrZeroedHeaderIsRejected()

	public function testFormattingStripsTheDashesOfTheTraceIdAndMarksItSampled(): void {
		$header = (new TraceParent())->format(traceId: '4BF92F35-77B3-4DA6-A3CE-929D0E0E4736', spanId: '00f067aa0ba902b7');

		$this->assertSame(expected: '00-4bf92f3577b34da6a3ce929d0e0e4736-00f067aa0ba902b7-01', actual: $header);
	}//end testFormattingStripsTheDashesOfTheTraceIdAndMarksItSampled()

	public function testAFormattedHeaderParsesBackToTheSameIds(): void {
		$traceParent = new TraceParent();
		$spanId = $traceParent->newSpanId();
		$parsed = $traceParent->parse(header: $traceParent->format(traceId: '4bf92f35-77b3-4da6-a3ce-929d0e0e4736', spanId: $spanId));

		$this->assertMatchesRegularExpression(pattern: '/^[0-9a-f]{16}$/', string: $spanId);
		$this->assertSame(expected: '4bf92f35-77b3-4da6-a3ce-929d0e0e4736', actual: $parsed['traceId']);
		$this->assertSame(expected: $spanId, actual: $parsed['parentSpanId']);
	}//end testAFormattedHeaderParsesBackToTheSameIds()
}//end class
