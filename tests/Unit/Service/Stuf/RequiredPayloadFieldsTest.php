<?php

/**
 * Unit tests for RequiredPayloadFields.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Stuf
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Stuf;

use OCA\Integriq\Service\Stuf\RequiredPayloadFields;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests that the first missing or blank required field of a payload is named.
 */
#[CoversClass(RequiredPayloadFields::class)]
class RequiredPayloadFieldsTest extends TestCase {

	/**
	 * A payload with every required field filled gives no missing field.
	 *
	 * @return void
	 */
	public function testFirstMissingGivesNullWhenEveryFieldIsFilled(): void {
		$payload = ['bsn' => '123456782', 'zaaktype' => 'melding', 'count' => 0, 'flag' => false];

		$this->assertNull(actual: RequiredPayloadFields::firstMissing(fields: ['bsn', 'zaaktype', 'count', 'flag'], payload: $payload));
		$this->assertNull(actual: RequiredPayloadFields::firstMissing(fields: [], payload: []));

	}//end testFirstMissingGivesNullWhenEveryFieldIsFilled()

	/**
	 * A field that is absent or null is named.
	 *
	 * @return void
	 */
	public function testFirstMissingNamesAnAbsentOrNullField(): void {
		$this->assertSame(
			expected: 'zaaktype',
			actual: RequiredPayloadFields::firstMissing(fields: ['bsn', 'zaaktype'], payload: ['bsn' => '1'])
		);
		$this->assertSame(
			expected: 'bsn',
			actual: RequiredPayloadFields::firstMissing(fields: ['bsn'], payload: ['bsn' => null])
		);

	}//end testFirstMissingNamesAnAbsentOrNullField()

	/**
	 * A string that is empty or only whitespace counts as missing.
	 *
	 * @return void
	 */
	public function testFirstMissingNamesABlankString(): void {
		$this->assertSame(
			expected: 'bsn',
			actual: RequiredPayloadFields::firstMissing(fields: ['bsn'], payload: ['bsn' => ''])
		);
		$this->assertSame(
			expected: 'bsn',
			actual: RequiredPayloadFields::firstMissing(fields: ['bsn'], payload: ['bsn' => " \t\n"])
		);

	}//end testFirstMissingNamesABlankString()

	/**
	 * Zero, false and an empty array are values, not missing fields.
	 *
	 * @return void
	 */
	public function testFirstMissingAcceptsFalsyValuesThatAreNotBlankStrings(): void {
		$payload = ['zero' => 0, 'off' => false, 'none' => []];

		$this->assertNull(actual: RequiredPayloadFields::firstMissing(fields: ['zero', 'off', 'none'], payload: $payload));

	}//end testFirstMissingAcceptsFalsyValuesThatAreNotBlankStrings()

	/**
	 * With several fields missing, the first in the required order is named.
	 *
	 * @return void
	 */
	public function testFirstMissingNamesTheFirstInRequiredOrder(): void {
		$this->assertSame(
			expected: 'a',
			actual: RequiredPayloadFields::firstMissing(fields: ['a', 'b'], payload: ['b' => ''])
		);

	}//end testFirstMissingNamesTheFirstInRequiredOrder()
}//end class
