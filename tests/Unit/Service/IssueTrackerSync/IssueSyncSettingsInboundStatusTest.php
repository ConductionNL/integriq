<?php

/**
 * Tests that the admin settings keep the inbound status map.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Service\IssueTrackerSync\IssueSyncSettings;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;

/**
 * Saving the configuration keeps `inboundStatusMap`, so the sync reads it back.
 *
 * @spec openspec/changes/conduction-issues-import/specs/issue-tracker-sync/spec.md#requirement-an-imported-issue-lands-in-the-case-status-its-tracker-state-maps-onto
 */
class IssueSyncSettingsInboundStatusTest extends TestCase {

	/**
	 * A saved inbound status map is stored and read back into the configuration.
	 *
	 * @return void
	 */
	public function testASavedInboundStatusMapIsKept(): void {
		$stored    = '';
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use (&$stored): bool {
				$stored = $value;
				return true;
			}
		);
		$appConfig->method('getValueString')->willReturnCallback(
			function () use (&$stored): string {
				return $stored;
			}
		);

		$settings = new IssueSyncSettings(appConfig: $appConfig);
		$settings->save(values: ['repositories' => ['example-org/example-repo'], 'inboundStatusMap' => ['issue-uuid' => ['state:closed' => 'Gesloten']], 'unknown' => 1]);

		$this->assertSame(['issue-uuid' => ['state:closed' => 'Gesloten']], json_decode($stored, true)['inboundStatusMap']);
		$this->assertArrayNotHasKey('unknown', json_decode($stored, true));
		$this->assertSame('Gesloten', $settings->current()->statusFor(caseType: 'issue-uuid', issue: ['labels' => [], 'state' => 'closed']));
	}//end testASavedInboundStatusMapIsKept()
}//end class
