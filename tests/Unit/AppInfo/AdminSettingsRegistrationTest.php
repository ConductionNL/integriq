<?php

/**
 * The admin settings are a Nextcloud admin setting, so Nextcloud's own session decides who reaches them.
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
 * Reads the settings registration from appinfo/info.xml and the class it names.
 */
class AdminSettingsRegistrationTest extends TestCase {

	/**
	 * Read appinfo/info.xml.
	 *
	 * @return \SimpleXMLElement
	 */
	private function info(): \SimpleXMLElement {
		$info = simplexml_load_string((string)file_get_contents(dirname(__DIR__, 3) . '/appinfo/info.xml'));
		$this->assertNotFalse($info);

		return $info;

	}//end info()

	/**
	 * The admin settings are registered as the Nextcloud admin setting, and the class exists in the app namespace.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/platform-properties/spec.md#scenario-an-administrator-signs-in-through-the-organisations-identity-provider
	 */
	public function testTheAdminSettingsAreRegisteredAsTheNextcloudAdminSetting(): void {
		$info = $this->info();

		$this->assertSame('OCA\Integriq\Settings\IntegriqAdmin', trim((string)$info->settings->admin));
		$this->assertSame('OCA\Integriq\Sections\IntegriqAdmin', trim((string)$info->settings->{'admin-section'}));

		$source = (string)file_get_contents(dirname(__DIR__, 3) . '/lib/Settings/IntegriqAdmin.php');
		$this->assertStringContainsString('namespace OCA\Integriq\Settings;', $source);
		$this->assertMatchesRegularExpression('/class\s+IntegriqAdmin\s+extends\s+\S+/', $source);

	}//end testTheAdminSettingsAreRegisteredAsTheNextcloudAdminSetting()

	/**
	 * The app registers exactly one admin setting and no login of its own, so a person without a session meets Nextcloud's login.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/platform-properties/spec.md#scenario-a-person-who-is-not-signed-in
	 */
	public function testTheAppHasNoLoginOfItsOwn(): void {
		$info = $this->info();

		$this->assertCount(1, $info->settings->admin);
		$this->assertCount(0, $info->settings->personal);

		$routes = (string)file_get_contents(dirname(__DIR__, 3) . '/appinfo/routes.php');
		$this->assertDoesNotMatchRegularExpression('#\'url\'\s*=>\s*\'/(api/)?(login|logout|signin|sign-in|password)\b#i', $routes);

	}//end testTheAppHasNoLoginOfItsOwn()
}//end class
