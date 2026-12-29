<?php

/**
 * OutboundRecord unit tests
 *
 * One record as an export adapter receives it keeps its correlation id and its
 * mapped data as given.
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
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/exchange-jobs/spec.md#requirement-req-005-export-handlers-hand-records-to-the-existing-adapters
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Exchange;

use OCA\Integriq\Service\Exchange\OutboundRecord;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

/**
 * Tests for OutboundRecord.
 */
#[CoversClass(OutboundRecord::class)]
final class OutboundRecordTest extends TestCase {

	/**
	 * The correlation id and the mapped data come back as given, data in its own key order.
	 *
	 * @return void
	 */
	public function testARecordKeepsItsCorrelationIdAndData(): void {
		$data   = ['name' => 'Anna', 'city' => 'Utrecht', 'tags' => ['a', 'b']];
		$record = new OutboundRecord(kenmerk: 'job-7:rec-42', data: $data);

		$this->assertSame(expected: 'job-7:rec-42', actual: $record->kenmerk);
		$this->assertSame(expected: $data, actual: $record->data);
	}//end testARecordKeepsItsCorrelationIdAndData()

	/**
	 * A record with no mapped fields holds an empty array.
	 *
	 * @return void
	 */
	public function testARecordWithoutFieldsHoldsAnEmptyArray(): void {
		$record = new OutboundRecord(kenmerk: 'job-7:rec-43', data: []);

		$this->assertSame(expected: [], actual: $record->data);
	}//end testARecordWithoutFieldsHoldsAnEmptyArray()

	/**
	 * Both fields are read-only, so an adapter cannot change the record it was handed.
	 *
	 * @return void
	 */
	public function testTheFieldsAreReadOnly(): void {
		foreach (['kenmerk', 'data'] as $field) {
			$this->assertTrue(condition: (new ReflectionProperty(OutboundRecord::class, $field))->isReadOnly(), message: $field);
		}
	}//end testTheFieldsAreReadOnly()
}//end class
