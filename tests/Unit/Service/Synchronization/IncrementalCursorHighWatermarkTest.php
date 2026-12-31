<?php

/**
 * Tests for IncrementalCursor::highWatermark: the value read per record and the highest one kept.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-cursor-watermark-advances-only-after-a-complete-successful-fetch-req-017
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\Service\Synchronization\IncrementalCursor;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

/**
 * The watermark is the highest cursor value as a string, JSON encoded when the value is not a scalar.
 */
class IncrementalCursorHighWatermarkTest extends TestCase {

	/**
	 * The highest value wins, a dotted path is followed and a non-record row is skipped.
	 *
	 * @return void
	 */
	public function testTheHighestValueWins(): void {
		$records = [['m' => ['at' => '2026-01-02']], 'not a record', ['m' => ['at' => '2026-03-01']], ['m' => ['at' => '2026-02-01']]];

		$this->assertSame(expected: '2026-03-01', actual: IncrementalCursor::highWatermark(sourceConfig: ['cursorField' => 'm.at'], records: $records));
	}//end testTheHighestValueWins()

	/**
	 * A value that is not a scalar is compared and returned as its JSON text.
	 *
	 * @return void
	 */
	public function testANonScalarValueIsJsonEncoded(): void {
		$actual = IncrementalCursor::highWatermark(sourceConfig: ['cursorField' => 'v'], records: [['v' => ['a' => 1]]]);

		$this->assertSame(expected: '{"a":1}', actual: $actual);
	}//end testANonScalarValueIsJsonEncoded()

	/**
	 * Without a cursor field or without records there is no watermark; a record lacking the field is refused.
	 *
	 * @return void
	 */
	public function testNoFieldNoRecordsAndAMissingValue(): void {
		$this->assertNull(actual: IncrementalCursor::highWatermark(sourceConfig: [], records: [['v' => 1]]));
		$this->assertNull(actual: IncrementalCursor::highWatermark(sourceConfig: ['cursorField' => 'v'], records: []));

		$this->expectException(exception: UnexpectedValueException::class);
		IncrementalCursor::highWatermark(sourceConfig: ['cursorField' => 'v'], records: [['other' => 1]]);
	}//end testNoFieldNoRecordsAndAMissingValue()
}//end class
