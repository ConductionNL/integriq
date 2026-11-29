<?php

/**
 * Unit tests for integriq's admin settings template.
 *
 * The admin page mounts its own bundle (integriq-adminSettings.js), which does
 * not inline the nextcloud-vue stylesheet; the page has to link the copy webpack
 * writes to css/nextcloud-vue.css, as templates/index.php does for the app.
 * Without it the shell's board look and the underline tab strip of board
 * IqBeheerinstellingen draw as unstyled buttons.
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
 * Tests for templates/settings/admin.php.
 *
 * @spec openspec/changes/archive/2026-11-29-admin-settings-tabs/tasks.md
 */
class AdminSettingsTemplateTest extends TestCase {
	/**
	 * The app root, three levels up from tests/Unit/Settings.
	 *
	 * @return string
	 */
	private function root(): string {
		return dirname(__DIR__, 3);
	}//end root()

	/**
	 * The admin template links the library stylesheet before the admin bundle.
	 *
	 * @return void
	 */
	public function testAdminTemplateLinksTheLibraryStylesheet(): void {
		$template = (string) file_get_contents($this->root() . '/templates/settings/admin.php');

		$style  = strpos($template, "Util::addStyle(\$appId, 'nextcloud-vue');");
		$script = strpos($template, "Util::addScript(\$appId, \$appId . '-adminSettings');");

		$this->assertNotFalse(condition: $style, message: 'the admin page links css/nextcloud-vue.css');
		$this->assertNotFalse(condition: $script, message: 'the admin page loads the admin bundle');
		$this->assertLessThan(expected: $script, actual: $style, message: 'the stylesheet is linked before the bundle runs');
	}//end testAdminTemplateLinksTheLibraryStylesheet()

	/**
	 * The stylesheet the template links is the one webpack copies into css/.
	 *
	 * @return void
	 */
	public function testWebpackWritesTheLinkedStylesheet(): void {
		$config = (string) file_get_contents($this->root() . '/webpack.config.js');

		$this->assertStringContainsString(needle: 'LibraryStylesheetCopy', haystack: $config);
	}//end testWebpackWritesTheLinkedStylesheet()
}//end class
