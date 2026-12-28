<?php

/**
 * The server join of the shared package fixture, which the browser join is also checked against.
 *
 * @category  Test
 * @package   OCA\Integriq\Tests\Unit\Command\Integration
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link      https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/configuration-export-import/spec.md#scenario-one-fixture-pins-both-joins
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command\Integration;

use OCA\Integriq\Command\Integration\ConfigurationDirectoryCodec;
use OCA\Integriq\Service\Security\SensitiveFieldRegistry;
use PHPUnit\Framework\TestCase;

/**
 * ConfigurationDirectoryCodec::join() turns tests/fixtures/configuration-package/package into joined.json.
 * tests/vitest/configurationFolderParity.spec.js holds the browser join to the same file.
 */
final class ConfigurationDirectoryCodecParityTest extends TestCase {

	/**
	 * The fixture folder.
	 */
	private const FIXTURE = __DIR__.'/../../../fixtures/configuration-package';

	/**
	 * Reading the fixture folder and joining it gives the shared joined.json, key for key and in order.
	 *
	 * @return void
	 */
	public function testTheFixtureJoinsIntoTheSharedDocument(): void {
		$codec    = new ConfigurationDirectoryCodec(sensitiveFields: new SensitiveFieldRegistry());
		$expected = json_decode((string) file_get_contents(self::FIXTURE.'/joined.json'), true, 512, JSON_THROW_ON_ERROR);

		$joined = $codec->join(files: $codec->readDirectory(directory: self::FIXTURE.'/package'));

		$this->assertSame(expected: $expected, actual: $joined);
		$this->assertSame(expected: ['name' => 'A source without a slug', 'type' => 'api'], actual: $joined['components']['sources']['no-slug']);
	}//end testTheFixtureJoinsIntoTheSharedDocument()
}//end class
