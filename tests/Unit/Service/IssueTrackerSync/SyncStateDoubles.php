<?php

/**
 * An IssueSyncState over an in-memory app config and a recording audit trail, for the sync's tests.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Service\IssueTrackerSync\FieldReconciler;
use OCA\Integriq\Service\IssueTrackerSync\IssueCaseFields;
use OCA\Integriq\Service\IssueTrackerSync\IssueSyncState;
use OCA\OpenRegister\Kernel\Contracts\ObjectActivityAuditInterface;
use OCP\IAppConfig;

/**
 * Mixed into a TestCase: `syncState($values, $audits)` keeps app-config writes in `$values` and
 * audit entries in `$audits`, both by reference, so a test can seed and inspect them.
 */
trait SyncStateDoubles {
	/**
	 * A real IssueSyncState over in-memory doubles.
	 *
	 * @param array<string, string>            $values App-config key to value.
	 * @param array<int, array<string, mixed>> $audits The audit entries written, as {objectUuid, action, context}.
	 *
	 * @return IssueSyncState
	 */
	private function syncState(array &$values=[], array &$audits=[]): IssueSyncState {
		$appConfig = $this->createMock(originalClassName: IAppConfig::class);
		$appConfig->method('getValueString')->willReturnCallback(
			function (string $app, string $key, string $default='') use (&$values): string {
				return ($values[$key] ?? $default);
			}
		);
		$appConfig->method('setValueString')->willReturnCallback(
			function (string $app, string $key, string $value) use (&$values): bool {
				$values[$key] = $value;
				return true;
			}
		);
		$audit = $this->createMock(originalClassName: ObjectActivityAuditInterface::class);
		$audit->method('record')->willReturnCallback(
			function (string $objectUuid, string $action, array $context=[]) use (&$audits): void {
				$audits[] = ['objectUuid' => $objectUuid, 'action' => $action, 'context' => $context];
			}
		);

		return new IssueSyncState(appConfig: $appConfig, audit: $audit, reconciler: new FieldReconciler(), fields: new IssueCaseFields());
	}//end syncState()
}//end trait
