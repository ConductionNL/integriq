<?php

/**
 * Unit tests for TraceEnding.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Helper
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/changes/gateway-trace-save-after-response/specs/execution-trace/spec.md#requirement-trace-persistence-as-one-execution_trace-object-per-execution-req-004
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Helper;

use OCA\Integriq\Service\Helper\TraceEnding;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * How a trace ends: for good, or to be resumed.
 */
#[CoversClass(TraceEnding::class)]
final class TraceEndingTest extends TestCase {

	/**
	 * An ending is final unless a kind says otherwise.
	 *
	 * @return void
	 */
	public function testAnEndingIsFinalByDefault(): void {
		$ending = new TraceEnding(status: 'ok');

		$this->assertSame(expected: 'ok', actual: $ending->status);
		$this->assertNull(actual: $ending->error);
		$this->assertSame(expected: TraceEnding::FINAL, actual: $ending->kind);
		$this->assertFalse(condition: $ending->isResume());
	}//end testAnEndingIsFinalByDefault()

	/**
	 * The kind chosen from the resume flag is the one the ending reports.
	 *
	 * @return void
	 */
	public function testKindOfMapsTheResumeFlag(): void {
		$this->assertSame(expected: TraceEnding::RESUME, actual: TraceEnding::kindOf(resume: true));
		$this->assertSame(expected: TraceEnding::FINAL, actual: TraceEnding::kindOf(resume: false));
	}//end testKindOfMapsTheResumeFlag()

	/**
	 * A resumable ending reports itself as one and keeps its error.
	 *
	 * @return void
	 */
	public function testAResumeEndingKeepsItsErrorAndSaysResume(): void {
		$error  = ['code' => 503, 'message' => 'upstream busy'];
		$ending = new TraceEnding(status: 'error', error: $error, kind: TraceEnding::kindOf(resume: true));

		$this->assertTrue(condition: $ending->isResume());
		$this->assertSame(expected: $error, actual: $ending->error);
		$this->assertSame(expected: 'error', actual: $ending->status);
	}//end testAResumeEndingKeepsItsErrorAndSaysResume()

	/**
	 * A final ending with an error is not a resume.
	 *
	 * @return void
	 */
	public function testAFinalEndingWithAnErrorIsNotAResume(): void {
		$ending = new TraceEnding(status: 'error', error: ['code' => 400], kind: TraceEnding::kindOf(resume: false));

		$this->assertFalse(condition: $ending->isResume());
	}//end testAFinalEndingWithAnErrorIsNotAResume()
}//end class
