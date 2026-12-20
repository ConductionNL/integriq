<?php

/**
 * Leave in the Jira and Tempo sync: the whole year of each person with a changed booking.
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

use OCA\Integriq\Service\JiraTempoSync\JiraIds;
use OCA\Integriq\Service\JiraTempoSync\LeaveSync;
use OCA\Integriq\Service\JiraTempoSync\ObjectUpserter;
use OCA\Integriq\Service\JiraTempoSync\TempoWorklogPager;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-006: a changed leave booking re-coalesces the person's year.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-leave-becomes-humaniq-leave-requests-req-jts-006
 */
class LeaveSyncTest extends TestCase {
	/**
	 * A changed Monday booking re-reads the year and keeps the range id of its Friday.
	 *
	 * @return void
	 */
	public function testAChangedBookingRecoalescesThePersonsYear(): void {
		$reader = new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(body: ['results' => [self::leave(date: '2026-01-09'), self::leave(date: '2026-01-12')], 'metadata' => []]),
			]
		);
		$written  = [];
		$upserter = $this->createMock(originalClassName: ObjectUpserter::class);
		$upserter->method('upsert')->willReturnCallback(
			function (array $target, array $payload) use (&$written): string {
				[$register, $schema] = [(string) $target['register'], (string) $target['schema']];
				$written[] = [$register, $schema, $payload];
				return 'created';
			}
		);
		$changed = [self::leave(date: '2026-01-12'), ['author' => ['accountId' => 'acc-2'], 'startDate' => '2026-01-12']];

		$counts = (new LeaveSync(pager: new TempoWorklogPager(reader: $reader), upserter: $upserter))->sync(
			changed: $changed,
			options: ['target' => ['register' => 'humaniq', 'schema' => 'leaveRequest'], 'userMap' => ['acc-1' => 'alice'], 'dryRun' => false]
		);

		self::assertSame(expected: ['complete' => true, 'years' => 1, 'created' => 1, 'updated' => 0, 'unchanged' => 0, 'failed' => 0], actual: $counts);
		self::assertSame(expected: '/worklogs/user/acc-1', actual: $reader->calls[0]['endpoint']);
		self::assertSame(expected: '2026-01-01', actual: $reader->calls[0]['query']['from']);
		self::assertSame(expected: '2026-12-31', actual: $reader->calls[0]['query']['to']);
		self::assertSame(expected: (new JiraIds())->uuid(kind: 'leave', ident: 'acc-1:holiday:2026-01-09'), actual: $written[0][2]['@self']['id']);
		self::assertSame(expected: '2026-01-12', actual: $written[0][2]['endDate']);
		self::assertSame(expected: 'leaveRequest', actual: $written[0][1]);
	}//end testAChangedBookingRecoalescesThePersonsYear()

	/**
	 * A failed year read is reported incomplete and writes nothing.
	 *
	 * @return void
	 */
	public function testAFailedYearReadIsIncomplete(): void {
		$reader   = new ScriptedSourceReader(answers: [['status' => 429, 'body' => [], 'retryAfter' => 10, 'error' => 'The source answered HTTP 429.']]);
		$upserter = $this->createMock(originalClassName: ObjectUpserter::class);
		$upserter->expects($this->never())->method('upsert');

		$counts = (new LeaveSync(pager: new TempoWorklogPager(reader: $reader), upserter: $upserter))->sync(
			changed: [self::leave(date: '2026-03-02')],
			options: ['target' => [], 'userMap' => [], 'dryRun' => false]
		);

		self::assertFalse(condition: $counts['complete']);
	}//end testAFailedYearReadIsIncomplete()

	/**
	 * A synthetic VERLOF booking of 8 hours.
	 *
	 * @param string $date The date.
	 *
	 * @return array<string, mixed> The worklog.
	 */
	private static function leave(string $date): array {
		return [
			'tempoWorklogId'   => crc32($date),
			'author'           => ['accountId' => 'acc-1'],
			'startDate'        => $date,
			'timeSpentSeconds' => 28800,
			'attributes'       => ['values' => [['key' => '_Acount_', 'value' => 'VERLOF']]],
		];
	}//end leave()
}//end class
