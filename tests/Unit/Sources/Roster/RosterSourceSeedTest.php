<?php

/**
 * The four rostering sources ship seeded and dormant.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Sources\Roster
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

namespace OCA\Integriq\Tests\Unit\Sources\Roster;

use PHPUnit\Framework\TestCase;

/**
 * Reads lib/sources.seed.json as the seeder does.
 */
class RosterSourceSeedTest extends TestCase {

	/**
	 * Exactly four roster rows, one per system, each disabled.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/rostering-import/spec.md#scenario-all-four-rostering-rows-are-seeded-and-dormant
	 */
	public function testTheFourRosteringRowsAreSeededAndDormant(): void {
		$seed = json_decode((string)file_get_contents(dirname(__DIR__, 4) . '/lib/sources.seed.json'), true);
		$this->assertIsArray($seed);

		$roster = array_values(
			array_filter(
				$seed['sources'],
				static fn (array $row): bool => str_starts_with((string)($row['id'] ?? ''), 'roster-')
			)
		);

		$this->assertSame(
			['roster-zermelo', 'roster-untis-oneroster', 'roster-xedule', 'roster-timeedit'],
			array_column($roster, 'id')
		);
		foreach ($roster as $row) {
			$this->assertFalse($row['isEnabled'], $row['id'] . ' must ship dormant');
		}

	}//end testTheFourRosteringRowsAreSeededAndDormant()
}//end class
