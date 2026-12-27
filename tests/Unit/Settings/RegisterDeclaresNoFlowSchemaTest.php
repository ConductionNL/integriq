<?php

/**
 * No shipped register descriptor declares the retired `flow` schema.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/flow-orchestration/spec.md#scenario-the-register-declares-no-flow-schema
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;

/**
 * Flows run on OpenRegister's engine, so Integriq declares no `flow` schema in
 * its register, its mock register or any register.d fragment.
 */
#[CoversNothing]
class RegisterDeclaresNoFlowSchemaTest extends TestCase {

	/**
	 * No descriptor declares the slug `flow`.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/flow-orchestration/spec.md#scenario-the-register-declares-no-flow-schema
	 */
	public function testNoDescriptorDeclaresTheFlowSlug(): void {
		$settings    = dirname(__DIR__, 3) . '/lib/Settings';
		$descriptors = array_merge(
			[$settings . '/integriq_register.json', $settings . '/integriq_mock_register.json'],
			(array)glob($settings . '/register.d/*.json')
		);
		$this->assertGreaterThan(2, count($descriptors), 'the fragments must be found, or the test checks nothing');

		foreach ($descriptors as $file) {
			$data = json_decode((string)file_get_contents($file), true);
			$this->assertIsArray($data, basename($file) . ' must be valid JSON');
			$schemas = ($data['components']['schemas'] ?? []);
			$this->assertArrayNotHasKey('flow', $schemas, basename($file) . ' declares the retired flow schema');
		}

	}//end testNoDescriptorDeclaresTheFlowSlug()
}//end class
