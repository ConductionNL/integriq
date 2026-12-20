<?php

/**
 * The four LVS result-import suppliers ship seeded and dormant.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Sources\Lvs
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

namespace OCA\Integriq\Tests\Unit\Sources\Lvs;

use OCA\Integriq\Sources\Lvs\UwlrResultImportSourceAdapter;
use PHPUnit\Framework\TestCase;

/**
 * Reads lib/sources.seed.json as the seeder does.
 */
class LvsSourceSeedTest extends TestCase {

	/**
	 * Exactly four LVS rows, one per supplier, each disabled, sharing one adapter class.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/lvs-result-import/spec.md#scenario-all-four-supplier-rows-are-seeded-and-dormant
	 */
	public function testAllFourSupplierRowsAreSeededAndDormant(): void {
		$seed = json_decode((string)file_get_contents(dirname(__DIR__, 4) . '/lib/sources.seed.json'), true);
		$this->assertIsArray($seed);

		$lvs = array_values(
			array_filter(
				$seed['sources'],
				static fn (array $row): bool => ($row['subCategory'] ?? null) === 'lvs-result-import'
			)
		);

		$this->assertSame(['lvs-cito-dult', 'lvs-iep', 'lvs-boom', 'lvs-dia'], array_column($lvs, 'id'));
		foreach ($lvs as $row) {
			$this->assertFalse($row['isEnabled'], $row['id'] . ' must ship dormant');
			$this->assertSame(UwlrResultImportSourceAdapter::class, $row['adapterClass']);
		}

	}//end testAllFourSupplierRowsAreSeededAndDormant()
}//end class
