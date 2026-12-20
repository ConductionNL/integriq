<?php

/**
 * Tempo leave bookings map onto humaniq leave requests as the importer maps them.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\JiraTempoSync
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

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\TempoLeaveMapper;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-006. The expected payloads were produced by jira-migration
 * `transform.build_leave_objects(...)['requests']` on the same synthetic worklogs.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-leave-becomes-humaniq-leave-requests-req-jts-006
 */
class TempoLeaveMapperTest extends TestCase {
	/**
	 * A synthetic Tempo worklog on one account.
	 *
	 * @param string $accountId The author.
	 * @param string $day       The date.
	 * @param int    $seconds   The time spent.
	 * @param string $account   The Tempo account.
	 *
	 * @return array<string,mixed>
	 */
	private static function worklog(string $accountId, string $day, int $seconds, string $account): array {
		return [
			'author'           => ['accountId' => $accountId],
			'startDate'        => $day,
			'timeSpentSeconds' => $seconds,
			'attributes'       => ['values' => [['key' => '_Acount_', 'value' => $account]]],
		];
	}//end worklog()

	/**
	 * Friday and Monday merge, a later day stands alone, sick leave and other people are separate.
	 *
	 * @return void
	 */
	public function testLeaveIsCoalescedAsTheImporterDoes(): void {
		$worklogs = [
			self::worklog(accountId: 'acc-1', day: '2026-01-09', seconds: 28800, account: 'VERLOF'),
			self::worklog(accountId: 'acc-1', day: '2026-01-12', seconds: 28800, account: 'VERLOF'),
			self::worklog(accountId: 'acc-1', day: '2026-01-20', seconds: 14400, account: 'verlof'),
			self::worklog(accountId: 'acc-1', day: '2026-01-13', seconds: 28800, account: 'CONDUCTION'),
			self::worklog(accountId: 'acc-2', day: '2026-02-02', seconds: 28800, account: 'VERLOF'),
			self::worklog(accountId: 'acc-1', day: '2026-01-14', seconds: 28800, account: 'PROJ'),
		];

		$requests = (new TempoLeaveMapper())->requests(worklogs: $worklogs, userMap: ['acc-1' => 'jdoe']);

		$this->assertSame(
			expected: [
				[
					'@self'      => ['id' => '7f0db243-b2c4-5a47-b458-e2b5f4b623f7'],
					'employeeId' => 'ca15fcb6-863c-561e-8fc8-07b1f19d649b',
					'userId'     => 'jdoe',
					'leaveType'  => 'holiday',
					'startDate'  => '2026-01-09',
					'endDate'    => '2026-01-12',
					'hours'      => 16.0,
					'status'     => 'approved',
					'reason'     => 'Gemigreerd uit Tempo (2 boeking(en), account VERLOF)',
				],
				[
					'@self'      => ['id' => '5fd04f80-0101-5891-8bd5-f05811817c98'],
					'employeeId' => 'ca15fcb6-863c-561e-8fc8-07b1f19d649b',
					'userId'     => 'jdoe',
					'leaveType'  => 'holiday',
					'startDate'  => '2026-01-20',
					'endDate'    => '2026-01-20',
					'hours'      => 4.0,
					'status'     => 'approved',
					'reason'     => 'Gemigreerd uit Tempo (1 boeking(en), account VERLOF)',
				],
				[
					'@self'      => ['id' => '5e5bc664-9779-5a99-8640-d7889f830524'],
					'employeeId' => 'ca15fcb6-863c-561e-8fc8-07b1f19d649b',
					'userId'     => 'jdoe',
					'leaveType'  => 'sick',
					'startDate'  => '2026-01-13',
					'endDate'    => '2026-01-13',
					'hours'      => 8.0,
					'status'     => 'approved',
					'reason'     => 'Gemigreerd uit Tempo (1 boeking(en), account CONDUCTION/Verzuim)',
				],
				[
					'@self'      => ['id' => 'bd4e116e-6a8e-5123-b1d5-de24def72bf1'],
					'employeeId' => 'b195efbc-9698-5f4b-9fa0-9dfab96f32d9',
					'userId'     => 'ex-acc-2',
					'leaveType'  => 'holiday',
					'startDate'  => '2026-02-02',
					'endDate'    => '2026-02-02',
					'hours'      => 8.0,
					'status'     => 'approved',
					'reason'     => 'Gemigreerd uit Tempo (1 boeking(en), account VERLOF)',
				],
			],
			actual: $requests
		);
	}//end testLeaveIsCoalescedAsTheImporterDoes()

	/**
	 * A gap of four days is not bridged; out-of-order bookings are sorted first.
	 *
	 * @return void
	 */
	public function testAGapLongerThanAWeekendSplitsTheRange(): void {
		$ranges = TempoLeaveMapper::coalesce(entries: [['2026-03-09', 8.0], ['2026-03-02', 8.0], ['2026-03-05', 4.0]]);

		$this->assertSame(
			expected: [
				['start' => '2026-03-02', 'end' => '2026-03-05', 'hours' => 12.0, 'bookings' => 2],
				['start' => '2026-03-09', 'end' => '2026-03-09', 'hours' => 8.0, 'bookings' => 1],
			],
			actual: $ranges
		);
	}//end testAGapLongerThanAWeekendSplitsTheRange()
}//end class
