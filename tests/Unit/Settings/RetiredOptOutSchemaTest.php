<?php

/**
 * The `recipient_opt_out` schema and the repair step that read it are retired.
 *
 * Opt-outs live in integriq's own table (`integriq_opt_outs`). The OpenRegister
 * schema they were first stored under was kept one release as read-only
 * history, the source of the MigrateOptOutsToTable copy; with the copy run on
 * every instance it is gone, and so is the step. A schema that comes back would
 * be an empty, deny-all store that nothing reads, and a step that comes back
 * would read a schema that no longer exists.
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
 *
 * @spec openspec/specs/outbound-sender-identity/spec.md#requirement-req-osi-014-opt-outs-live-in-a-table-integriq-owns
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * Nothing ships the retired opt-out schema or its copy step.
 */
class RetiredOptOutSchemaTest extends TestCase {

	/**
	 * The retired schema slug.
	 *
	 * @var string
	 */
	private const SLUG = 'recipient_opt_out';

	/**
	 * Neither register declares the schema, lists it on the register or seeds an object of it.
	 *
	 * @spec openspec/specs/outbound-sender-identity/spec.md#scenario-the-old-opt-out-schema-is-retired
	 *
	 * @return void
	 */
	public function testNoRegisterShipsTheRetiredSchema(): void {
		$root = dirname(__DIR__, 3);
		$fragments = glob($root . '/lib/Settings/register.d/*.json');
		if ($fragments === false) {
			$fragments = [];
		}

		$files = array_merge([$root . '/lib/Settings/integriq_register.json', $root . '/lib/Settings/integriq_mock_register.json'], $fragments);

		foreach ($files as $file) {
			$register = json_decode((string)file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
			unset($register['_comment']);
			$this->assertStringNotContainsString(
				needle: '"' . self::SLUG . '"',
				haystack: (string)json_encode($register),
				message: basename($file) . ' still ships the retired ' . self::SLUG . ' schema.'
			);
		}
	}//end testNoRegisterShipsTheRetiredSchema()

	/**
	 * The repair step that copied the schema into the table is no longer registered or present.
	 *
	 * @spec openspec/specs/outbound-sender-identity/spec.md#scenario-the-old-opt-out-schema-is-retired
	 *
	 * @return void
	 */
	public function testTheCopyStepIsRetired(): void {
		$root = dirname(__DIR__, 3);

		$this->assertStringNotContainsString(
			needle: 'MigrateOptOutsToTable',
			haystack: (string)file_get_contents($root . '/appinfo/info.xml'),
			message: 'info.xml still registers the retired copy step.'
		);
		$this->assertFileDoesNotExist(filename: $root . '/lib/Repair/MigrateOptOutsToTable.php');
		$this->assertFileDoesNotExist(filename: $root . '/lib/Outbound/Identity/OptOutTableMigrator.php');

		foreach ((glob($root . '/lib/Repair/*.php') ?: []) as $step) {
			$this->assertStringNotContainsString(
				needle: self::SLUG,
				haystack: (string)file_get_contents($step),
				message: basename($step) . ' still reads the retired ' . self::SLUG . ' schema.'
			);
		}
	}//end testTheCopyStepIsRetired()
}//end class
