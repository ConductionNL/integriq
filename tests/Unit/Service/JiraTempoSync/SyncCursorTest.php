<?php

/**
 * The cursor of the Jira and Tempo synchronisations.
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

use OCA\Integriq\Service\JiraTempoSync\SyncCursor;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-004: incremental by the remote's own clock, one minute of overlap,
 * the backfill from the end of the dump on a first run.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class SyncCursorTest extends TestCase {
	/**
	 * Without a cursor a read starts at the end of the dump.
	 *
	 * @return void
	 */
	public function testAFirstRunBackfillsFromTheEndOfTheDump(): void {
		self::assertSame(expected: '2026-08-24T00:00:00Z', actual: (new SyncCursor())->tempoFrom(cursor: null));
		$jql = (new SyncCursor())->jql(cursor: null, scope: ['projects' => [], 'timeZone' => 'Europe/Amsterdam']);
		self::assertSame(expected: 'updated >= "2026/08/24 02:00" ORDER BY updated ASC', actual: $jql);
	}//end testAFirstRunBackfillsFromTheEndOfTheDump()

	/**
	 * The read starts one minute before the cursor, in the Jira account's time zone.
	 *
	 * @return void
	 */
	public function testTheReadOverlapsTheCursorByOneMinute(): void {
		$jql = (new SyncCursor())->jql(cursor: '2026-12-20T09:15:30+00:00', scope: ['projects' => ['ABC', 'DEF'], 'timeZone' => 'Europe/Amsterdam']);

		self::assertSame(expected: 'project in ("ABC", "DEF") AND updated >= "2026/12/20 10:14" ORDER BY updated ASC', actual: $jql);
		self::assertSame(expected: '2026-12-20T09:14:30Z', actual: (new SyncCursor())->tempoFrom(cursor: '2026-12-20T10:15:30+01:00'));
	}//end testTheReadOverlapsTheCursorByOneMinute()

	/**
	 * A project key that is not a key never reaches the JQL.
	 *
	 * @return void
	 */
	public function testOnlyProjectKeysReachTheJql(): void {
		$jql = (new SyncCursor())->jql(cursor: null, scope: ['projects' => ['ABC', 'x) OR (1=1', ''], 'timeZone' => 'UTC']);

		self::assertStringStartsWith(prefix: 'project in ("ABC") AND ', string: $jql);
	}//end testOnlyProjectKeysReachTheJql()

	/**
	 * Issues whose write failed are read again by id next to the incremental clause; anything else is dropped.
	 *
	 * @return void
	 */
	public function testFailedIssuesAreReadAgainById(): void {
		$jql = (new SyncCursor())->jql(cursor: null, scope: ['projects' => ['ABC'], 'timeZone' => 'UTC', 'retry' => ['10001', '1) OR (1=1', '10002']]);

		self::assertSame(expected: '(project in ("ABC") AND updated >= "2026/08/24 00:00") OR id in (10001, 10002) ORDER BY updated ASC', actual: $jql);
	}//end testFailedIssuesAreReadAgainById()

	/**
	 * The cursor only moves forward, and ignores what it cannot read.
	 *
	 * @return void
	 */
	public function testTheCursorOnlyMovesForward(): void {
		$cursor  = new SyncCursor();
		$current = '2026-12-20T10:00:00+01:00';
		self::assertSame(expected: $current, actual: $cursor->later(current: null, candidate: '2026-12-20T10:00:00.000+0100'));
		self::assertSame(expected: $current, actual: $cursor->later(current: $current, candidate: '2026-12-20T08:59:00Z'));
		self::assertSame(expected: '2026-12-20T09:01:00+00:00', actual: $cursor->later(current: $current, candidate: '2026-12-20T09:01:00Z'));
		self::assertSame(expected: $current, actual: $cursor->later(current: $current, candidate: 'not a date'));
		self::assertNull(actual: $cursor->later(current: null, candidate: null));
	}//end testTheCursorOnlyMovesForward()
}//end class
