<?php

/**
 * The two SWV hand-off receivers ship seeded and dormant.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Sources\Swv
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

namespace OCA\Integriq\Tests\Unit\Sources\Swv;

use OCA\Integriq\Sources\Swv\SwvHandoffSourceAdapter;
use PHPUnit\Framework\TestCase;

/**
 * Reads lib/sources.seed.json as the seeder does.
 */
class SwvSourceSeedTest extends TestCase {

	/**
	 * Exactly two SWV rows, one per receiver, each disabled, sharing one adapter class.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/swv-handoff/spec.md#scenario-both-receiver-rows-are-seeded-and-dormant
	 */
	public function testBothReceiverRowsAreSeededAndDormant(): void {
		$seed = json_decode((string)file_get_contents(dirname(__DIR__, 4) . '/lib/sources.seed.json'), true);
		$this->assertIsArray($seed);

		$swv = array_values(
			array_filter(
				$seed['sources'],
				static fn (array $row): bool => ($row['subCategory'] ?? null) === 'swv-handoff'
			)
		);

		$this->assertSame(['swv-kindkans', 'swv-ldos'], array_column($swv, 'id'));
		foreach ($swv as $row) {
			$this->assertFalse($row['isEnabled'], $row['id'] . ' must ship dormant');
			$this->assertSame(SwvHandoffSourceAdapter::class, $row['adapterClass']);
		}

	}//end testBothReceiverRowsAreSeededAndDormant()
}//end class
