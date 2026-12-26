<?php

/**
 * SyncFeedDeclarations is registered as a repair step.
 *
 * Nextcloud runs only the repair steps `appinfo/info.xml` names. The step was
 * written but never registered, so an app's `lib/Settings/feeds.json` was never
 * synced into feed endpoints (integriq#5352, found by gate-98). It belongs in
 * both hooks a deployment reaches, after `InitializeRegister`, which creates
 * the schema the endpoints are written to.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Repair
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 *
 * @spec openspec/specs/declared-data-feeds/spec.md#requirement-an-app-declares-its-data-feeds-in-a-file-req-ddf-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Repair;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Scenario: The sync runs on install and upgrade.
 */
class SyncFeedDeclarationsRegistrationTest extends TestCase {

	private const STEP = 'OCA\\Integriq\\Repair\\SyncFeedDeclarations';

	/**
	 * The hooks a deployment reaches on install and on upgrade.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function hooks(): array {
		return ['install' => ['install'], 'upgrade' => ['post-migration']];
	}//end hooks()

	/**
	 * The step runs once in the hook, after InitializeRegister.
	 *
	 * @param string $hook The repair-steps hook.
	 *
	 * @return void
	 */
	#[DataProvider('hooks')]
	public function testTheFeedSyncRunsAfterTheRegisterImport(string $hook): void {
		// Parsed from a string: Nextcloud's test bootstrap denies the external
		// entity loader, which makes simplexml_load_file() answer false.
		$info = simplexml_load_string(data: (string)file_get_contents(filename: __DIR__ . '/../../../appinfo/info.xml'));
		$this->assertNotFalse(condition: $info);
		$steps = array_map(callback: 'strval', array: iterator_to_array(iterator: $info->{'repair-steps'}->{$hook}->step, preserve_keys: false));

		$runs = count(value: array_keys(array: $steps, filter_value: self::STEP, strict: true));
		$this->assertSame(expected: 1, actual: $runs, message: $hook . ' runs the feed sync exactly once');
		$register = array_search(needle: 'OCA\\Integriq\\Repair\\InitializeRegister', haystack: $steps, strict: true);
		$this->assertIsInt(actual: $register);
		$this->assertGreaterThan(expected: $register, actual: array_search(needle: self::STEP, haystack: $steps, strict: true));
	}//end testTheFeedSyncRunsAfterTheRegisterImport()
}//end class
