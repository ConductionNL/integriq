<?php

/**
 * Unit tests for CaseIdFields: reading a case's properties and clearing the ones that held outside ids.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command\ContractIds;

use OCA\Integriq\Command\ContractIds\CaseIdFields;
use PHPUnit\Framework\TestCase;

/**
 * Properties are read by name, dropped by name, and a contract field counts as empty when it holds no text.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 */
final class CaseIdFieldsTest extends TestCase {

	/**
	 * A concrete subclass that makes the protected helpers callable.
	 *
	 * @return object
	 */
	private function fields(): object {
		return new class extends CaseIdFields {
			/**
			 * @param array<string, mixed> $case  The case.
			 * @param list<string>         $names The names.
			 *
			 * @return array<string, mixed>
			 */
			public function callWithout(array $case, array $names): array {
				return $this->withoutProperties(case: $case, names: $names);
			}

			/**
			 * @param array<string, mixed>  $contract The contract.
			 * @param array<string, string> $fields   The fields.
			 *
			 * @return array<string, string>
			 */
			public function callLacking(array $contract, array $fields): array {
				return $this->lacking(contract: $contract, fields: $fields);
			}

			/**
			 * @param array<string, mixed> $case The case.
			 *
			 * @return array<string, mixed>
			 */
			public function callProperties(array $case): array {
				return $this->properties(case: $case);
			}

			/**
			 * @param mixed $value The value.
			 *
			 * @return string
			 */
			public function callText(mixed $value): string {
				return $this->text(value: $value);
			}
		};
	}//end fields()

	/**
	 * Only the named properties leave the case; the rest keep their order and the other keys stay.
	 *
	 * @return void
	 */
	public function testWithoutPropertiesDropsOnlyTheNamedOnes(): void {
		$case = [
			'title'      => 'Case',
			'properties' => [
				['name' => 'jiraKey', 'value' => 'ABC-1'],
				['name' => 'keep', 'value' => 'yes'],
				['name' => 'jiraId', 'value' => '10001'],
				'not an entry',
				['value' => 'nameless'],
			],
		];

		$result = $this->fields()->callWithout(case: $case, names: ['jiraKey', 'jiraId']);

		$this->assertSame(expected: 'Case', actual: $result['title']);
		$this->assertSame(
			expected: [
				['name' => 'keep', 'value' => 'yes'],
				'not an entry',
				['value' => 'nameless'],
			],
			actual: $result['properties']
		);
	}//end testWithoutPropertiesDropsOnlyTheNamedOnes()

	/**
	 * A case without a properties list comes back unchanged.
	 *
	 * @return void
	 */
	public function testWithoutPropertiesLeavesACaseWithoutAListAlone(): void {
		$fields = $this->fields();

		$this->assertSame(expected: ['title' => 'Case'], actual: $fields->callWithout(case: ['title' => 'Case'], names: ['jiraKey']));
		$this->assertSame(expected: ['properties' => 'text'], actual: $fields->callWithout(case: ['properties' => 'text'], names: ['jiraKey']));
	}//end testWithoutPropertiesLeavesACaseWithoutAListAlone()

	/**
	 * A field counts as lacking when it is absent, empty, whitespace or not a scalar; text keeps it out.
	 *
	 * @return void
	 */
	public function testLackingKeepsOnlyFieldsWithoutText(): void {
		$contract = [
			'blank'  => '   ',
			'filled' => 'ABC-1',
			'list'   => ['ABC-2'],
			'number' => 0,
		];
		$fields   = [
			'absent' => 'a',
			'blank'  => 'b',
			'filled' => 'c',
			'list'   => 'd',
			'number' => 'e',
		];

		$this->assertSame(
			expected: ['absent' => 'a', 'blank' => 'b', 'list' => 'd'],
			actual: $this->fields()->callLacking(contract: $contract, fields: $fields)
		);
	}//end testLackingKeepsOnlyFieldsWithoutText()

	/**
	 * Properties are read into a name-to-value map; malformed entries are skipped, a missing value is null.
	 *
	 * @return void
	 */
	public function testPropertiesMapsNamesToValues(): void {
		$case = [
			'properties' => [
				['name' => 'jiraKey', 'value' => 'ABC-1'],
				['name' => 'empty'],
				['name' => 7, 'value' => 'numeric name'],
				'not an entry',
				['name' => 'jiraKey', 'value' => 'ABC-2'],
			],
		];

		$this->assertSame(
			expected: ['jiraKey' => 'ABC-2', 'empty' => null],
			actual: $this->fields()->callProperties(case: $case)
		);
	}//end testPropertiesMapsNamesToValues()

	/**
	 * A case without a properties list has no properties.
	 *
	 * @return void
	 */
	public function testPropertiesIsEmptyWithoutAList(): void {
		$fields = $this->fields();

		$this->assertSame(expected: [], actual: $fields->callProperties(case: []));
		$this->assertSame(expected: [], actual: $fields->callProperties(case: ['properties' => 'text']));
	}//end testPropertiesIsEmptyWithoutAList()

	/**
	 * Scalars are trimmed to text; arrays, objects and null become an empty string.
	 *
	 * @return void
	 */
	public function testTextTrimsScalarsAndBlanksTheRest(): void {
		$fields = $this->fields();

		$this->assertSame(expected: 'ABC-1', actual: $fields->callText(value: '  ABC-1 '));
		$this->assertSame(expected: '42', actual: $fields->callText(value: 42));
		$this->assertSame(expected: '1', actual: $fields->callText(value: true));
		$this->assertSame(expected: '', actual: $fields->callText(value: null));
		$this->assertSame(expected: '', actual: $fields->callText(value: ['ABC-1']));
		$this->assertSame(expected: '', actual: $fields->callText(value: new \stdClass()));
	}//end testTextTrimsScalarsAndBlanksTheRest()
}//end class
