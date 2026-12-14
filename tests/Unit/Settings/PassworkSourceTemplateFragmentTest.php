<?php

/**
 * The Passwork source template shipped by the passwork-source change.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Settings
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

namespace OCA\Integriq\Tests\Unit\Settings;

use PHPUnit\Framework\TestCase;

/**
 * REQ-PWK-002: integriq seeds a `passwork` source template with the
 * `passwork-session` login and the raw response header, and holds no value of
 * any organisation.
 *
 * @spec openspec/changes/passwork-source/specs/passwork-source/spec.md#requirement-integriq-ships-a-passwork-source-template-req-pwk-002
 */
class PassworkSourceTemplateFragmentTest extends TestCase {
	/**
	 * The template source object of the fragment.
	 *
	 * @return array<string, mixed>
	 */
	private function template(): array {
		$path = (__DIR__ . '/../../../lib/Settings/register.d/passwork-source-template.json');
		$this->assertFileExists(filename: $path, message: 'the template must be a register.d fragment, which the import reads');

		$fragment = json_decode(file_get_contents($path), true);
		$this->assertIsArray(actual: $fragment, message: 'the fragment must be readable JSON');

		$objects = ($fragment['components']['objects'] ?? []);
		$this->assertCount(expectedCount: 1, haystack: $objects);
		$this->assertSame(expected: 'integriq', actual: $objects[0]['@self']['register']);
		$this->assertSame(expected: 'source', actual: $objects[0]['@self']['schema']);
		$this->assertSame(expected: 'passwork', actual: $objects[0]['@self']['slug']);

		return $objects[0];
	}//end template()

	/**
	 * The template logs in with the Passwork session and asks for raw answers.
	 *
	 * @return void
	 */
	public function testTheTemplateUsesThePassworkSessionAndRawAnswers(): void {
		$template = $this->template();

		$this->assertSame(expected: 'passwork-session', actual: $template['auth']);
		$this->assertSame(expected: 'raw', actual: $template['configuration']['headers']['X-Response-Format']);
		$this->assertArrayHasKey(key: 'credentialId', array: $template['configuration']['authentication']);
	}//end testTheTemplateUsesThePassworkSessionAndRawAnswers()

	/**
	 * The template holds no token, URL or credential id, and ships switched off.
	 *
	 * @return void
	 */
	public function testTheTemplateHoldsNoValueOfAnyOrganisation(): void {
		$template = $this->template();

		$this->assertSame(expected: '', actual: $template['location']);
		$this->assertSame(expected: '', actual: $template['configuration']['authentication']['credentialId']);
		$this->assertFalse(condition: $template['isEnabled']);
		$this->assertArrayNotHasKey(key: 'Authorization', array: $template['configuration']['headers']);
		$this->assertArrayNotHasKey(key: 'X-Master-Key-Hash', array: $template['configuration']['headers']);
		$this->assertArrayNotHasKey(key: 'apikey', array: $template);
		$this->assertArrayNotHasKey(key: 'password', array: $template);
	}//end testTheTemplateHoldsNoValueOfAnyOrganisation()
}//end class
