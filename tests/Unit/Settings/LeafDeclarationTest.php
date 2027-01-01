<?php

/**
 * The integration leaves the merged register declares, and the schemas that stay without any.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use OCA\Integriq\Repair\InitializeRegister;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Four leaves on two schemas, nothing else: files, deck and talk on source,
 * calendar on synchronization.
 *
 * @coversNothing
 */
class LeafDeclarationTest extends TestCase {

	private const SETTINGS = __DIR__ . '/../../../lib/Settings';

	/**
	 * The `configuration.linkedTypes` of every schema of the merged register that has any.
	 *
	 * @return array<string,array<int,string>> The leaves, keyed by schema slug.
	 */
	private static function leavesBySchema(): array {
		$register = json_decode((string)file_get_contents(self::SETTINGS . '/integriq_register.json'), true);
		$files = glob(self::SETTINGS . '/register.d/*.json');
		sort($files);
		$merge = new ReflectionMethod(InitializeRegister::class, 'deepMergeConfig');
		foreach ($files as $file) {
			$register = $merge->invoke(null, $register, json_decode((string)file_get_contents($file), true));
		}

		$leaves = [];
		foreach (($register['components']['schemas'] ?? []) as $slug => $schema) {
			$linked = $schema['configuration']['linkedTypes'] ?? null;
			if ($linked !== null) {
				$leaves[$slug] = $linked;
			}
		}

		return $leaves;
	}//end leavesBySchema()

	/**
	 * @spec openspec/specs/integration-leaves/spec.md#requirement-the-leaf-surface-is-declared-in-the-register-and-the-manifest-and-is-exactly-four-leaves-on-two-schemas-req-ocl-001
	 *
	 * @return void
	 */
	public function testTheRegisterDeclaresFilesDeckTalkOnSourceAndCalendarOnSynchronization(): void {
		$leaves = self::leavesBySchema();

		$this->assertSame(expected: ['deck', 'files', 'talk'], actual: $this->sorted(values: $leaves['source'] ?? []), message: 'source leaves');
		$this->assertSame(expected: ['calendar'], actual: $leaves['synchronization'] ?? [], message: 'synchronization leaves');
	}//end testTheRegisterDeclaresFilesDeckTalkOnSourceAndCalendarOnSynchronization()

	/**
	 * @spec openspec/specs/integration-leaves/spec.md#requirement-every-other-schema-and-leaf-type-stays-off-until-a-spec-change-argues-otherwise-req-ocl-004
	 *
	 * @return void
	 */
	public function testNoOtherSchemaCarriesALeaf(): void {
		$this->assertSame(
			expected: ['source', 'synchronization'],
			actual: $this->sorted(values: array_keys(self::leavesBySchema())),
			message: 'only source and synchronization carry linkedTypes'
		);
	}//end testNoOtherSchemaCarriesALeaf()

	/**
	 * Sort a list of strings.
	 *
	 * @param array<int,string> $values The values.
	 *
	 * @return array<int,string> The values, sorted.
	 */
	private function sorted(array $values): array {
		sort($values);

		return $values;
	}//end sorted()
}//end class
