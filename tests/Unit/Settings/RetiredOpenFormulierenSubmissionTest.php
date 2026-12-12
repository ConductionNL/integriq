<?php

/**
 * The Open Formulieren staging schema and its drain are retired.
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
 * @spec openspec/changes/archive/2026-12-08-open-formulieren-submits-into-its-case/tasks.md#task-1.4
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * Nothing ships the retired `openformulieren_submission` schema, its page, its drain or its handoff.
 */
class RetiredOpenFormulierenSubmissionTest extends TestCase {

	/**
	 * The retired schema slug.
	 *
	 * @var string
	 */
	private const SLUG = 'openformulieren_submission';

	/**
	 * Neither register declares the schema, lists it on the register or seeds an object of it.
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
	 * No page of the manifest reads the schema.
	 *
	 * @return void
	 */
	public function testNoPageReadsTheRetiredSchema(): void {
		$manifest = (string)file_get_contents(dirname(__DIR__, 3) . '/src/manifest.json');

		$this->assertStringNotContainsString(needle: '"' . self::SLUG . '"', haystack: $manifest);
	}//end testNoPageReadsTheRetiredSchema()

	/**
	 * The drain command, the staging service and their actions are gone.
	 *
	 * @return void
	 */
	public function testTheDrainAndTheHandoffAreRetired(): void {
		$root = dirname(__DIR__, 3);

		$this->assertStringNotContainsString(
			needle: 'OpenFormulierenDrain',
			haystack: (string)file_get_contents($root . '/appinfo/info.xml'),
			message: 'info.xml still registers the retired drain command.'
		);
		$this->assertFileDoesNotExist(filename: $root . '/lib/Command/OpenFormulierenDrain.php');
		$this->assertFileDoesNotExist(filename: $root . '/lib/Service/OpenFormulieren/SubmissionDrain.php');
		$this->assertFileDoesNotExist(filename: $root . '/lib/Service/OpenFormulierenIntakeService.php');

		$actions = (string)file_get_contents($root . '/lib/actions.seed.json');
		$this->assertStringNotContainsString(needle: '"open-formulieren.status"', haystack: $actions);
		$this->assertStringNotContainsString(needle: '"open-formulieren.handoff"', haystack: $actions);
	}//end testTheDrainAndTheHandoffAreRetired()
}//end class
