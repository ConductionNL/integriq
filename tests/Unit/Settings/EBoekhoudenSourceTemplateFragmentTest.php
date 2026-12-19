<?php

/**
 * Tests for the seeded e-Boekhouden source template (accounting-source-eboekhouden task 3.1).
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Settings;

use OCA\Integriq\Service\Adapter\Saas\Accounting\EBoekhouden\EBoekhoudenClient;
use PHPUnit\Framework\TestCase;

/**
 * The template points at the documented API root and holds no organisation's values.
 *
 * @spec openspec/changes/accounting-source-eboekhouden/specs/accounting-source/spec.md#requirement-credentials-stay-in-the-credential-store-req-acs-004
 */
class EBoekhoudenSourceTemplateFragmentTest extends TestCase {

	/**
	 * The single seeded object.
	 *
	 * @return array<string,mixed>
	 */
	private function template(): array {
		$path = (__DIR__.'/../../../lib/Settings/register.d/eboekhouden-source-template.json');
		$this->assertFileExists(filename: $path);

		$fragment = json_decode((string) file_get_contents($path), true);
		$this->assertIsArray(actual: $fragment);

		$objects = ($fragment['components']['objects'] ?? []);
		$this->assertCount(expectedCount: 1, haystack: $objects);
		$this->assertSame(expected: 'integriq', actual: $objects[0]['@self']['register']);
		$this->assertSame(expected: 'source', actual: $objects[0]['@self']['schema']);
		$this->assertSame(expected: 'eboekhouden', actual: $objects[0]['@self']['slug']);

		return $objects[0];
	}//end template()

	/**
	 * The template uses the client's API root and the session login, and withholds bodies.
	 *
	 * @return void
	 */
	public function testTheTemplateMatchesTheClient(): void {
		$template = $this->template();

		$this->assertSame(expected: EBoekhoudenClient::BASE_URL, actual: $template['location']);
		$this->assertSame(expected: 'eboekhouden-session', actual: $template['auth']);
		$this->assertTrue(condition: $template['configuration']['withholdBodies']);
	}//end testTheTemplateMatchesTheClient()

	/**
	 * The template holds no token or credential and ships disabled.
	 *
	 * @return void
	 */
	public function testTheTemplateHoldsNoValueOfAnyOrganisation(): void {
		$template = $this->template();

		$this->assertSame(expected: '', actual: $template['configuration']['authentication']['credentialId']);
		$this->assertFalse(condition: $template['isEnabled']);
		$this->assertArrayNotHasKey(key: 'Authorization', array: $template['configuration']['headers']);
		$this->assertArrayNotHasKey(key: 'apikey', array: $template);
		$this->assertArrayNotHasKey(key: 'accessToken', array: $template['configuration']);
	}//end testTheTemplateHoldsNoValueOfAnyOrganisation()
}//end class
