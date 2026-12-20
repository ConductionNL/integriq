<?php

/**
 * The app manifest names the schema generation it is written against.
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

use PHPUnit\Framework\TestCase;

/**
 * `manifest.version` tracks the manifest SCHEMA generation, which `$schema`
 * also names, not the app release.
 */
class ManifestSchemaGenerationTest extends TestCase {

	/**
	 * The manifest's version is a 2.x version and its `$schema` is app-manifest-v2.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/openconnector-app-manifest/spec.md#scenario-the-manifest-declares-the-schema-generation-it-is-written-against
	 */
	public function testTheVersionMatchesTheSchemaGenerationTheManifestNames(): void {
		$manifest = json_decode((string)file_get_contents(__DIR__ . '/../../../src/manifest.json'), true);
		$this->assertIsArray($manifest);

		$this->assertMatchesRegularExpression('/^2\.\d+\.\d+$/', (string)($manifest['version'] ?? ''));
		$this->assertMatchesRegularExpression('#/app-manifest-v2\.schema\.json$#', (string)($manifest['$schema'] ?? ''));

	}//end testTheVersionMatchesTheSchemaGenerationTheManifestNames()
}//end class
