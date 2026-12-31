<?php

/**
 * Unit tests for ColumnMappingValidator.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Migration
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

namespace OCA\Integriq\Tests\Unit\Migration;

use OCA\Integriq\Migration\ColumnMapping;
use OCA\Integriq\Migration\ColumnMappingValidator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests that a column mapping is refused with one plain sentence per problem.
 */
#[CoversClass(ColumnMappingValidator::class)]
class ColumnMappingValidatorTest extends TestCase {

	/**
	 * The validator under test.
	 *
	 * @var ColumnMappingValidator
	 */
	private ColumnMappingValidator $validator;

	/**
	 * Build a validator and the mapping of a two-column file.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->validator = new ColumnMappingValidator();

	}//end setUp()

	/**
	 * A mapping from the columns "Naam" and "Mail" onto "name" and "email".
	 *
	 * @return ColumnMapping
	 */
	private function mapping(): ColumnMapping {
		return ColumnMapping::fromArray(
			[
				'name'    => 'contacts',
				'kind'    => 'contact',
				'columns' => ['Naam' => 'name', 'Mail' => 'email'],
			]
		);

	}//end mapping()

	/**
	 * Targets that exist in the schema give no refusal.
	 *
	 * @return void
	 */
	public function testValidateTargetsAcceptsMappedFieldsThatTheSchemaHas(): void {
		$this->assertSame(expected: [], actual: $this->validator->validateTargets($this->mapping(), ['name', 'email', 'phone']));

	}//end testValidateTargetsAcceptsMappedFieldsThatTheSchemaHas()

	/**
	 * A target the schema lacks is named in its own refusal.
	 *
	 * @return void
	 */
	public function testValidateTargetsNamesEachFieldTheSchemaLacks(): void {
		$this->assertSame(
			expected: ['The target schema has no field named "email".'],
			actual: $this->validator->validateTargets($this->mapping(), ['name'])
		);
		$this->assertCount(expectedCount: 2, haystack: $this->validator->validateTargets($this->mapping(), []));

	}//end testValidateTargetsNamesEachFieldTheSchemaLacks()

	/**
	 * Targets are compared exactly, not loosely.
	 *
	 * @return void
	 */
	public function testValidateTargetsComparesStrictly(): void {
		$refusals = $this->validator->validateTargets($this->mapping(), ['Name', 'Email']);

		$this->assertCount(expectedCount: 2, haystack: $refusals);

	}//end testValidateTargetsComparesStrictly()

	/**
	 * Every required field that is mapped gives no refusal.
	 *
	 * @return void
	 */
	public function testValidateRequiredAcceptsWhenEveryRequiredFieldIsMapped(): void {
		$this->assertSame(expected: [], actual: $this->validator->validateRequired($this->mapping(), ['name']));
		$this->assertSame(expected: [], actual: $this->validator->validateRequired($this->mapping(), []));

	}//end testValidateRequiredAcceptsWhenEveryRequiredFieldIsMapped()

	/**
	 * A required field that no column feeds is named in its own refusal.
	 *
	 * @return void
	 */
	public function testValidateRequiredNamesEachRequiredFieldThatIsNotMapped(): void {
		$this->assertSame(
			expected: [
				'The required field "phone" is not mapped to any column.',
				'The required field "id" is not mapped to any column.',
			],
			actual: $this->validator->validateRequired($this->mapping(), ['name', 'phone', 'id'])
		);

	}//end testValidateRequiredNamesEachRequiredFieldThatIsNotMapped()

	/**
	 * Columns the delivered file has give no refusal.
	 *
	 * @return void
	 */
	public function testValidateColumnsAcceptsWhenTheFileHasEveryMappedColumn(): void {
		$this->assertSame(expected: [], actual: $this->validator->validateColumns($this->mapping(), ['Mail', 'Extra', 'Naam']));

	}//end testValidateColumnsAcceptsWhenTheFileHasEveryMappedColumn()

	/**
	 * A mapped column the file lacks is named in its own refusal.
	 *
	 * @return void
	 */
	public function testValidateColumnsNamesEachMappedColumnTheFileLacks(): void {
		$this->assertSame(
			expected: ['The delivered file has no column named "Mail".'],
			actual: $this->validator->validateColumns($this->mapping(), ['Naam'])
		);

		// Header names are compared case-sensitively.
		$this->assertCount(expectedCount: 2, haystack: $this->validator->validateColumns($this->mapping(), ['naam', 'mail']));

	}//end testValidateColumnsNamesEachMappedColumnTheFileLacks()

	/**
	 * A numeric column key is compared with the file's header as text.
	 *
	 * @return void
	 */
	public function testValidateColumnsComparesNumericColumnKeysAsText(): void {
		$mapping = ColumnMapping::fromArray(['name' => 'n', 'kind' => 'k', 'columns' => [0 => 'name']]);

		$this->assertSame(expected: [], actual: $this->validator->validateColumns($mapping, ['0']));
		$this->assertSame(
			expected: ['The delivered file has no column named "0".'],
			actual: $this->validator->validateColumns($mapping, ['1'])
		);

	}//end testValidateColumnsComparesNumericColumnKeysAsText()
}//end class
