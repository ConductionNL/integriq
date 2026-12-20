<?php

/**
 * The Jira and Tempo pagers.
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

use OCA\Integriq\Service\JiraTempoSync\JiraIssuePager;
use OCA\Integriq\Service\JiraTempoSync\TempoWorklogPager;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-004: `search/jql` with `nextPageToken`, Tempo by `updatedFrom` and
 * offset, and a cursor that advances only after a complete read.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
class PagersTest extends TestCase {
	/**
	 * Jira pages follow nextPageToken until the last page, and the cursor is the latest `updated`.
	 *
	 * @return void
	 */
	public function testJiraFollowsTheNextPageToken(): void {
		$reader = new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(body: ['issues' => [self::issue(id: '1', updated: '2026-12-20T10:00:00.000+0100')], 'nextPageToken' => 'tok-2']),
				ScriptedSourceReader::ok(body: ['issues' => [self::issue(id: '2', updated: '2026-12-20T11:30:00.000+0100')], 'isLast' => true]),
			]
		);

		$jql  = 'updated >= "2026/12/20 09:59" ORDER BY updated ASC';
		$read = (new JiraIssuePager(reader: $reader))->fetch(jql: $jql, fields: ['summary', 'updated'], cursor: '2026-12-20T09:00:00+00:00');

		self::assertTrue(condition: $read->complete);
		self::assertCount(expectedCount: 2, haystack: $read->items);
		self::assertSame(expected: '2026-12-20T11:30:00+01:00', actual: $read->cursor);
		self::assertSame(expected: 2, actual: $read->calls);
		self::assertSame(expected: '/rest/api/3/search/jql', actual: $reader->calls[0]['endpoint']);
		self::assertSame(expected: 'jira-cloud', actual: $reader->calls[0]['slug']);
		self::assertArrayNotHasKey(key: 'nextPageToken', array: $reader->calls[0]['query']);
		self::assertSame(expected: 'tok-2', actual: $reader->calls[1]['query']['nextPageToken']);
		self::assertSame(expected: 'summary,updated', actual: $reader->calls[1]['query']['fields']);
	}//end testJiraFollowsTheNextPageToken()

	/**
	 * A failed page keeps the old cursor and passes on Retry-After.
	 *
	 * @return void
	 */
	public function testAnIncompleteJiraReadKeepsTheCursor(): void {
		$reader = new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(body: ['issues' => [self::issue(id: '1', updated: '2026-12-20T10:00:00.000+0100')], 'nextPageToken' => 'tok-2']),
				['status' => 429, 'body' => [], 'retryAfter' => 30, 'error' => 'The source answered HTTP 429.'],
			]
		);

		$read = (new JiraIssuePager(reader: $reader))->fetch(jql: 'x', fields: [], cursor: '2026-12-01T00:00:00+00:00');

		self::assertFalse(condition: $read->complete);
		self::assertSame(expected: '2026-12-01T00:00:00+00:00', actual: $read->cursor);
		self::assertSame(expected: 30, actual: $read->retryAfter);
		self::assertSame(expected: '*all', actual: $reader->calls[0]['query']['fields']);
		self::assertSame(expected: 1, actual: $read->counts()['items']);
	}//end testAnIncompleteJiraReadKeepsTheCursor()

	/**
	 * The page cap stops a read without moving the cursor.
	 *
	 * @return void
	 */
	public function testThePageCapLeavesTheRestForTheNextRun(): void {
		$page   = ScriptedSourceReader::ok(body: ['issues' => [self::issue(id: '1', updated: '2026-12-20T10:00:00.000+0100')], 'nextPageToken' => 'more']);
		$reader = new ScriptedSourceReader(answers: [$page, $page, $page]);

		$read = (new JiraIssuePager(reader: $reader, maxPages: 2))->fetch(jql: 'x', fields: [], cursor: null);

		self::assertFalse(condition: $read->complete);
		self::assertNull(actual: $read->cursor);
		self::assertSame(expected: 2, actual: $read->calls);
	}//end testThePageCapLeavesTheRestForTheNextRun()

	/**
	 * Tempo pages by offset while metadata.next is set, from the cursor minus the overlap.
	 *
	 * @return void
	 */
	public function testTempoPagesByOffset(): void {
		$reader = new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(
					body: [
						'results'  => [self::worklog(id: 1, updatedAt: '2026-12-20T09:00:00Z'), self::worklog(id: 2, updatedAt: '2026-12-20T09:05:00Z')],
						'metadata' => ['next' => 'https://api.tempo.io/4/worklogs?offset=2'],
					]
				),
				ScriptedSourceReader::ok(body: ['results' => [self::worklog(id: 3, updatedAt: '2026-12-20T08:00:00Z')], 'metadata' => []]),
			]
		);

		$read = (new TempoWorklogPager(reader: $reader))->fetch(cursor: '2026-12-20T08:30:00Z');

		self::assertTrue(condition: $read->complete);
		self::assertCount(expectedCount: 3, haystack: $read->items);
		self::assertSame(expected: '2026-12-20T09:05:00+00:00', actual: $read->cursor);
		self::assertSame(expected: 'tempo-cloud', actual: $reader->calls[0]['slug']);
		self::assertSame(expected: '/worklogs', actual: $reader->calls[0]['endpoint']);
		self::assertSame(expected: ['updatedFrom' => '2026-12-20T08:29:00Z', 'limit' => 1000, 'offset' => 0], actual: $reader->calls[0]['query']);
		self::assertSame(expected: 2, actual: $reader->calls[1]['query']['offset']);
	}//end testTempoPagesByOffset()

	/**
	 * A failed Tempo page keeps the old cursor.
	 *
	 * @return void
	 */
	public function testAnIncompleteTempoReadKeepsTheCursor(): void {
		$missing = ['status' => 0, 'body' => [], 'retryAfter' => null, 'error' => 'No source is configured under "tempo-cloud".'];
		$reader  = new ScriptedSourceReader(answers: [$missing]);

		$read = (new TempoWorklogPager(reader: $reader))->fetch(cursor: null);

		self::assertFalse(condition: $read->complete);
		self::assertNull(actual: $read->cursor);
		self::assertSame(expected: [], actual: $read->items);
		self::assertStringContainsString(needle: 'tempo-cloud', haystack: $read->error);
	}//end testAnIncompleteTempoReadKeepsTheCursor()

	/**
	 * A synthetic issue.
	 *
	 * @param string $id      The issue id.
	 * @param string $updated Its `updated`.
	 *
	 * @return array<string, mixed> The issue.
	 */
	private static function issue(string $id, string $updated): array {
		return ['id' => $id, 'key' => 'ABC-' . $id, 'fields' => ['summary' => 'Synthetic issue ' . $id, 'updated' => $updated]];
	}//end issue()

	/**
	 * A synthetic worklog.
	 *
	 * @param int    $id        The Tempo worklog id.
	 * @param string $updatedAt Its `updatedAt`.
	 *
	 * @return array<string, mixed> The worklog.
	 */
	private static function worklog(int $id, string $updatedAt): array {
		return ['tempoWorklogId' => $id, 'timeSpentSeconds' => 3600, 'startDate' => '2026-12-20', 'updatedAt' => $updatedAt];
	}//end worklog()
}//end class
