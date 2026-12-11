<?php

/**
 * The on/off switches and a job's schedule are the administrator's (integriq#2459).
 *
 * An upgrade that shipped the github-api source at a higher version wrote its
 * seeded `isEnabled: false` over the administrator's choice. OpenRegister's
 * import keeps a stored value of a property marked
 * `x-openregister-administrator-owned` (openregister#14658); this fragment
 * marks the fields that are the administrator's.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V.
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * The fragment marks real properties of the source and job schemas, and only those.
 */
class AdministratorOwnedSwitchesFragmentTest extends TestCase {

	private const KEYWORD = 'x-openregister-administrator-owned';

	/**
	 * The marked properties per schema.
	 *
	 * @return array<string, list<string>>
	 */
	private function marked(): array {
		$data = json_decode((string)file_get_contents(__DIR__ . '/../../../lib/Settings/register.d/99-administrator-owned-switches.json'), true);
		$this->assertIsArray($data, 'The fragment must be valid JSON.');

		$marked = [];
		foreach ($data['components']['schemas'] as $schema => $definition) {
			foreach ($definition['properties'] as $property => $keywords) {
				$this->assertSame([self::KEYWORD => true], $keywords, "$schema.$property only carries the mark");
				$marked[$schema][] = $property;
			}
		}

		return $marked;
	}//end marked()

	/**
	 * A source's switch, a job's switch and a job's schedule are marked.
	 *
	 * @return void
	 */
	public function testTheSwitchesAndTheScheduleAreTheAdministrators(): void {
		$this->assertSame(['source' => ['isEnabled'], 'job' => ['isEnabled', 'interval']], $this->marked());
	}//end testTheSwitchesAndTheScheduleAreTheAdministrators()

	/**
	 * Every marked property exists in the base register, so the merge marks a real field.
	 *
	 * @return void
	 */
	public function testEveryMarkedPropertyExistsInTheBaseRegister(): void {
		$register = json_decode((string)file_get_contents(__DIR__ . '/../../../lib/Settings/integriq_register.json'), true);
		foreach ($this->marked() as $schema => $properties) {
			foreach ($properties as $property) {
				$this->assertArrayHasKey($property, $register['components']['schemas'][$schema]['properties'], "$schema.$property");
			}
		}
	}//end testEveryMarkedPropertyExistsInTheBaseRegister()
}//end class
