<?php

/**
 * Unit tests for RejectionCapture: the job and target a rejection belongs to, with its code, status and time.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Exchange
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-006-a-rejected-record-is-a-dead-letter-with-a-correction-loop
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Exchange;

use OCA\Integriq\Service\Exchange\RejectionCapture;
use PHPUnit\Framework\TestCase;

/**
 * A capture starts with its job and target and no code, status or capture time.
 */
final class RejectionCaptureTest extends TestCase {

	/**
	 * The job and target are kept as given, and the rest starts empty.
	 *
	 * @return void
	 */
	public function testStartsWithJobAndTargetAndNothingElse(): void {
		$capture = new RejectionCapture(jobId: 'job-1', target: 'zaaksysteem');

		$this->assertSame(expected: 'job-1', actual: $capture->jobId);
		$this->assertSame(expected: 'zaaksysteem', actual: $capture->target);
		$this->assertSame(expected: '', actual: $capture->code);
		$this->assertSame(expected: '', actual: $capture->status);
		$this->assertSame(expected: '', actual: $capture->capturedAt);
	}//end testStartsWithJobAndTargetAndNothingElse()

	/**
	 * The code, status and capture time are set when the rejection is recorded.
	 *
	 * @return void
	 */
	public function testTheCodeStatusAndTimeCanBeRecorded(): void {
		$capture = new RejectionCapture(jobId: 'job-1', target: 'zaaksysteem');

		$capture->code       = 'E_SCHEMA';
		$capture->status     = 'failed';
		$capture->capturedAt = '2026-12-29T21:00:00+00:00';

		$this->assertSame(expected: 'E_SCHEMA', actual: $capture->code);
		$this->assertSame(expected: 'failed', actual: $capture->status);
		$this->assertSame(expected: '2026-12-29T21:00:00+00:00', actual: $capture->capturedAt);
	}//end testTheCodeStatusAndTimeCanBeRecorded()

	/**
	 * The job and the target are fixed once the capture exists.
	 *
	 * @return void
	 */
	public function testJobAndTargetAreReadOnly(): void {
		$capture = new RejectionCapture(jobId: 'job-1', target: 'zaaksysteem');

		$this->expectException(exception: \Error::class);
		$capture->jobId = 'job-2';
	}//end testJobAndTargetAreReadOnly()
}//end class
