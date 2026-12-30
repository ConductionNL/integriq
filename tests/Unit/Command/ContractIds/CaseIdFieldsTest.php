<?php

/**
 * Unit tests for CaseIdFields, the helpers the id-adoption commands share to
 * read and strip the id properties of a case.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Command\ContractIds
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/digital-post-adapter/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command\ContractIds;

use OCA\Integriq\Command\ContractIds\CaseIdFields;
use PHPUnit\Framework\TestCase;

/**
 * Tests the protected helpers of CaseIdFields through a subclass that exposes them.
 */
class CaseIdFieldsTest extends TestCase
{
	/**
	 * A subclass that makes the protected helpers callable.
	 *
	 * @return CaseIdFields The exposing subclass.
	 */
	private function fields(): CaseIdFields
	{
		return new class extends CaseIdFields {
			public function strip(array $case, array $names): array
			{
				return $this->withoutProperties(case: $case, names: $names);
			}

			public function missing(array $contract, array $fields): array
			{
				return $this->lacking(contract: $contract, fields: $fields);
			}

			public function values(array $case): array
			{
				return $this->properties(case: $case);
			}

			public function asText(mixed $value): string
			{
				return $this->text(value: $value);
			}
		};
	}//end fields()

	/**
	 * Named properties are dropped, the rest keep their order, and the list is re-indexed.
	 *
	 * @return void
	 */
	public function testWithoutPropertiesDropsNamedEntriesAndReindexes(): void
	{
		$case = ['id' => 'c1', 'properties' => [['name' => 'a', 'value' => 1], ['name' => 'b', 'value' => 2], 'loose', ['name' => 'c', 'value' => 3]]];

		$result = $this->fields()->strip($case, ['a', 'c']);

		self::assertSame([['name' => 'b', 'value' => 2], 'loose'], $result['properties']);
		self::assertSame('c1', $result['id']);
	}//end testWithoutPropertiesDropsNamedEntriesAndReindexes()

	/**
	 * A case without a property list is returned as it was.
	 *
	 * @return void
	 */
	public function testWithoutPropertiesLeavesACaseWithoutPropertiesAlone(): void
	{
		self::assertSame(['id' => 'c1'], $this->fields()->strip(['id' => 'c1'], ['a']));
		self::assertSame(['properties' => 'x'], $this->fields()->strip(['properties' => 'x'], ['a']));
	}//end testWithoutPropertiesLeavesACaseWithoutPropertiesAlone()

	/**
	 * Only the fields whose contract value is blank are reported as lacking, keyed as given.
	 *
	 * @return void
	 */
	public function testLackingReturnsTheFieldsWithoutAValue(): void
	{
		$contract = ['a' => 'x', 'b' => '  ', 'c' => null, 'd' => ['nested'], 'e' => 5];
		$fields   = ['a' => 'A', 'b' => 'B', 'c' => 'C', 'd' => 'D', 'e' => 'E', 'f' => 'F'];

		self::assertSame(['b' => 'B', 'c' => 'C', 'd' => 'D', 'f' => 'F'], $this->fields()->missing($contract, $fields));
	}//end testLackingReturnsTheFieldsWithoutAValue()

	/**
	 * Properties are read as a name to value map, skipping entries without a string name.
	 *
	 * @return void
	 */
	public function testPropertiesMapsNamesToValues(): void
	{
		$case = ['properties' => [['name' => 'a', 'value' => 1], ['name' => 'b'], ['value' => 9], ['name' => 7, 'value' => 8], 'x']];

		self::assertSame(['a' => 1, 'b' => null], $this->fields()->values($case));
	}//end testPropertiesMapsNamesToValues()

	/**
	 * A name that occurs twice keeps the value of its last entry.
	 *
	 * @return void
	 */
	public function testPropertiesKeepsTheLastValueOfARepeatedName(): void
	{
		$case = ['properties' => [['name' => 'a', 'value' => 1], ['name' => 'a', 'value' => 2]]];

		self::assertSame(['a' => 2], $this->fields()->values($case));
	}//end testPropertiesKeepsTheLastValueOfARepeatedName()

	/**
	 * No properties, or properties that are not a list, give an empty map.
	 *
	 * @return void
	 */
	public function testPropertiesIsEmptyWithoutAList(): void
	{
		self::assertSame([], $this->fields()->values([]));
		self::assertSame([], $this->fields()->values(['properties' => 'x']));
	}//end testPropertiesIsEmptyWithoutAList()

	/**
	 * Scalars become trimmed text; anything else becomes the empty string.
	 *
	 * @return void
	 */
	public function testTextTrimsScalarsAndBlanksTheRest(): void
	{
		$fields = $this->fields();

		self::assertSame('abc', $fields->asText('  abc '));
		self::assertSame('12', $fields->asText(12));
		self::assertSame('1', $fields->asText(true));
		self::assertSame('', $fields->asText(null));
		self::assertSame('', $fields->asText(['x']));
		self::assertSame('', $fields->asText(new \stdClass()));
	}//end testTextTrimsScalarsAndBlanksTheRest()
}//end class
