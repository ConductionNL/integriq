<?php

/**
 * The files that describe Integriq to the App Store and to readers say what the app really is.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\AppInfo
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

namespace OCA\Integriq\Tests\Unit\AppInfo;

use PHPUnit\Framework\TestCase;

/**
 * Reads the repository's own metadata and documentation files.
 */
class DistributionMetadataTest extends TestCase {

	/**
	 * The repository root.
	 *
	 * @return string The absolute path of the repository root.
	 */
	private function root(): string {
		return dirname(__DIR__, 3);
	}//end root()

	/**
	 * The contents of a repository file.
	 *
	 * @param string $path The path relative to the repository root.
	 *
	 * @return string The file contents.
	 */
	private function read(string $path): string {
		$contents = file_get_contents($this->root() . '/' . $path);
		$this->assertIsString($contents, $path . ' must be readable');

		return $contents;
	}//end read()

	/**
	 * The App Store licence is EUPL and no artifact declares AGPL for Integriq itself.
	 *
	 * @spec openspec/specs/app-distribution-metadata/spec.md#scenario-the-app-store-licence-token-is-eupl
	 *
	 * @return void
	 */
	public function testAppStoreLicenceIsEupl(): void {
		$info = simplexml_load_string($this->read('appinfo/info.xml'));
		$this->assertNotFalse($info);
		$licences = array_map('strval', iterator_to_array($info->licence, false));

		$this->assertCount(1, $licences);
		$this->assertStringStartsWith('eupl', strtolower($licences[0]));
		$this->assertDoesNotMatchRegularExpression('/agpl/i', $licences[0]);
		$this->assertMatchesRegularExpression('/^\s*license:\s*EUPL-1\.2\s*$/m', $this->read('publiccode.yml'));
		$this->assertDoesNotMatchRegularExpression('/license-AGPL/i', $this->read('README.md'));
	}//end testAppStoreLicenceIsEupl()

	/**
	 * The README names OpenRegister as required and never claims standalone operation.
	 *
	 * @spec openspec/specs/app-distribution-metadata/spec.md#scenario-readme-does-not-claim-standalone-operation
	 *
	 * @return void
	 */
	public function testReadmeDoesNotClaimStandaloneOperation(): void {
		$readme = $this->read('README.md');

		$this->assertDoesNotMatchRegularExpression('/standalone application|runs? (?:fully )?(?:standalone|without OpenRegister)|OpenRegister is optional/i', $readme);
		$this->assertMatchesRegularExpression('/required runtime dependency|hard runtime dependency/i', $readme);
		$this->assertStringContainsString('OpenRegister', $readme);
	}//end testReadmeDoesNotClaimStandaloneOperation()

	/**
	 * The design rules in config.yaml do not assert independence of OpenRegister.
	 *
	 * @spec openspec/specs/app-distribution-metadata/spec.md#scenario-configyaml-design-rule-matches-the-code-contract
	 *
	 * @return void
	 */
	public function testConfigYamlDoesNotAssertIndependenceOfOpenRegister(): void {
		$config = $this->read('openspec/config.yaml');

		$this->assertDoesNotMatchRegularExpression('/independent(?:ly)? of OpenRegister|no hard dependency|without OpenRegister|OpenRegister is optional|standalone/i', $config);
	}//end testConfigYamlDoesNotAssertIndependenceOfOpenRegister()

	/**
	 * The documented structure lists no lib/Db directory.
	 *
	 * @spec openspec/specs/app-distribution-metadata/spec.md#scenario-no-phantom-libdb-directory-in-the-documented-structure
	 *
	 * @return void
	 */
	public function testNoPhantomLibDbDirectoryIsDocumented(): void {
		$this->assertStringNotContainsString('lib/Db', $this->read('README.md'));
	}//end testNoPhantomLibDbDirectoryIsDocumented()
}//end class
