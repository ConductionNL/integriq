<?php

/**
 * Tests for the issue tracker sync admin screen.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Service\IssueTrackerSync\IssueSyncAdmin;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncConfig;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncJournal;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

/**
 * The admin screen shows the stored configuration with the journal, and saves only known keys.
 */
#[CoversClass(IssueSyncAdmin::class)]
#[UsesClass(IssueSyncSettings::class)]
#[UsesClass(IssueSyncJournal::class)]
final class IssueSyncAdminTest extends TestCase {

	/**
	 * An app config over an in-memory map of keys to values.
	 *
	 * @param array<string, string> $values The stored values by key.
	 *
	 * @return IAppConfig The app config.
	 */
	private function appConfig(array &$values): IAppConfig {
		$config = $this->createStub(type: IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default = '') use (&$values): string {
				return ($values[$key] ?? $default);
			}
		);
		$config->method('setValueString')->willReturnCallback(
			static function (string $app, string $key, string $value) use (&$values): bool {
				$values[$key] = $value;

				return true;
			}
		);

		return $config;
	}//end appConfig()

	/**
	 * The screen holds the stored configuration and the journal read back.
	 *
	 * @return void
	 */
	public function testTheScreenShowsTheConfigurationAndTheJournal(): void {
		$values = [
			IssueSyncConfig::APP_CONFIG_KEY  => '{"adapter":"github","repositories":["ConductionNL/integriq"]}',
			IssueSyncJournal::APP_CONFIG_KEY => '{"conflicts":[{"issue":7}],"unmapped":{"octocat":"2026-12-30T10:00:00Z"}}',
		];
		$admin  = new IssueSyncAdmin(settings: new IssueSyncSettings(appConfig: $this->appConfig(values: $values)));

		$screen = $admin->screen();

		$this->assertSame(expected: ['adapter' => 'github', 'repositories' => ['ConductionNL/integriq']], actual: $screen['configuration']);
		$this->assertNull(actual: $screen['journal']['lastRun']);
		$this->assertSame(expected: [['issue' => 7]], actual: $screen['journal']['conflicts']);
		$this->assertSame(expected: ['octocat' => '2026-12-30T10:00:00Z'], actual: $screen['journal']['unmapped']);
	}//end testTheScreenShowsTheConfigurationAndTheJournal()

	/**
	 * A fresh install shows an empty configuration and an empty journal.
	 *
	 * @return void
	 */
	public function testAFreshInstallShowsNothingStored(): void {
		$values = [];

		$screen = (new IssueSyncAdmin(settings: new IssueSyncSettings(appConfig: $this->appConfig(values: $values))))->screen();

		$this->assertSame(expected: [], actual: $screen['configuration']);
		$this->assertSame(expected: ['lastRun' => null, 'conflicts' => [], 'unmapped' => []], actual: $screen['journal']);
	}//end testAFreshInstallShowsNothingStored()

	/**
	 * Saving keeps the known keys, drops the others, and answers what is now stored.
	 *
	 * @return void
	 */
	public function testSavingKeepsOnlyKnownKeysAndAnswersTheStoredConfiguration(): void {
		$values = [];
		$admin  = new IssueSyncAdmin(settings: new IssueSyncSettings(appConfig: $this->appConfig(values: $values)));

		$saved = $admin->save(values: ['adapter' => 'github', 'dryRun' => true, 'secret' => 'leak']);

		$this->assertSame(expected: ['adapter' => 'github', 'dryRun' => true], actual: $saved);
		$this->assertSame(
			expected: ['adapter' => 'github', 'dryRun' => true],
			actual: json_decode(json: $values[IssueSyncConfig::APP_CONFIG_KEY], associative: true)
		);
		$this->assertSame(expected: $saved, actual: $admin->screen()['configuration']);
	}//end testSavingKeepsOnlyKnownKeysAndAnswersTheStoredConfiguration()
}//end class
