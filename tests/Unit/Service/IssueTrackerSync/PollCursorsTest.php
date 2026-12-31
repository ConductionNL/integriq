<?php

/**
 * Tests for the poll cursors of issue tracker sync (REQ-ITS-004).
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

use OCA\Integriq\Kernel\AppIdentity;
use OCA\Integriq\Service\IssueTrackerSync\PollCursors;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A repository's cursor is kept per repository, case-blind, in one app-config value.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
 */
#[CoversClass(PollCursors::class)]
final class PollCursorsTest extends TestCase {

	/**
	 * An app config that keeps the one value it is given, starting from the given JSON.
	 *
	 * @param string $stored The stored value.
	 *
	 * @return IAppConfig The app config.
	 */
	private function appConfig(string &$stored): IAppConfig {
		$config = $this->createStub(type: IAppConfig::class);
		$config->method('getValueString')->willReturnCallback(
			static function (string $app, string $key, string $default) use (&$stored): string {
				if ($app !== AppIdentity::APP_ID || $key !== PollCursors::APP_CONFIG_KEY) {
					return $default;
				}

				return $stored;
			}
		);
		$config->method('setValueString')->willReturnCallback(
			static function (string $app, string $key, string $value) use (&$stored): bool {
				if ($app === AppIdentity::APP_ID && $key === PollCursors::APP_CONFIG_KEY) {
					$stored = $value;
				}

				return true;
			}
		);

		return $config;
	}//end appConfig()

	/**
	 * Before the first complete fetch a repository has no cursor.
	 *
	 * @return void
	 */
	public function testARepositoryWithoutACursorHasNone(): void {
		$stored = '{}';

		$this->assertNull(actual: (new PollCursors(appConfig: $this->appConfig(stored: $stored)))->get(repository: 'ConductionNL/integriq'));
	}//end testARepositoryWithoutACursorHasNone()

	/**
	 * A cursor that is set is read back, whatever the case of the repository name.
	 *
	 * @return void
	 */
	public function testACursorIsReadBackCaseBlind(): void {
		$stored  = '{}';
		$cursors = new PollCursors(appConfig: $this->appConfig(stored: $stored));

		$cursors->set(repository: 'ConductionNL/Integriq', cursor: '2026-12-30T10:00:00Z');

		$this->assertSame(expected: '2026-12-30T10:00:00Z', actual: $cursors->get(repository: 'conductionnl/integriq'));
		$this->assertSame(expected: ['conductionnl/integriq' => '2026-12-30T10:00:00Z'], actual: json_decode(json: $stored, associative: true));
	}//end testACursorIsReadBackCaseBlind()

	/**
	 * Moving one repository's cursor keeps the others.
	 *
	 * @return void
	 */
	public function testMovingOneCursorKeepsTheOthers(): void {
		$stored  = '{"conductionnl/openregister":"2026-12-01T00:00:00Z","conductionnl/integriq":"2026-12-02T00:00:00Z"}';
		$cursors = new PollCursors(appConfig: $this->appConfig(stored: $stored));

		$cursors->set(repository: 'ConductionNL/integriq', cursor: '2026-12-30T10:00:00Z');

		$this->assertSame(expected: '2026-12-01T00:00:00Z', actual: $cursors->get(repository: 'ConductionNL/openregister'));
		$this->assertSame(expected: '2026-12-30T10:00:00Z', actual: $cursors->get(repository: 'ConductionNL/integriq'));
	}//end testMovingOneCursorKeepsTheOthers()

	/**
	 * A stored value that is not a JSON object, or a cursor that is empty or not text, counts as no cursor.
	 *
	 * @return void
	 */
	public function testAnUnreadableCursorCountsAsNone(): void {
		foreach (['not json', '"a string"', '{"conductionnl/integriq":""}', '{"conductionnl/integriq":42}'] as $value) {
			$stored = $value;

			$this->assertNull(
				actual: (new PollCursors(appConfig: $this->appConfig(stored: $stored)))->get(repository: 'ConductionNL/integriq'),
				message: $value
			);
		}
	}//end testAnUnreadableCursorCountsAsNone()

	/**
	 * Setting a cursor over an unreadable stored value starts a fresh map.
	 *
	 * @return void
	 */
	public function testSettingOverAnUnreadableValueStartsAFreshMap(): void {
		$stored = 'not json';

		(new PollCursors(appConfig: $this->appConfig(stored: $stored)))->set(repository: 'ConductionNL/integriq', cursor: '2026-12-30T10:00:00Z');

		$this->assertSame(expected: ['conductionnl/integriq' => '2026-12-30T10:00:00Z'], actual: json_decode(json: $stored, associative: true));
	}//end testSettingOverAnUnreadableValueStartsAFreshMap()
}//end class
