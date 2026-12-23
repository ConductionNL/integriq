<?php

/**
 * Tests for WorklogEntries.
 *
 * @category Tests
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

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\WorklogEntries;
use PHPUnit\Framework\TestCase;

/**
 * Worklogs find their issue key from the issue read or a chunked `id in (...)` lookup, then map to time entries.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-become-humaniq-time-entries-req-jts-005
 */
class WorklogEntriesTest extends TestCase {
	/**
	 * A one-and-a-half-hour worklog on the given issue id.
	 *
	 * @param int|string $issueId The issue id Tempo names.
	 * @param int        $id      The Tempo worklog id.
	 *
	 * @return array<string, mixed>
	 */
	private static function worklog(int|string $issueId, int $id=4242): array {
		return [
			'tempoWorklogId'   => $id,
			'issue'            => ['id' => $issueId],
			'author'           => ['accountId' => 'acc-1'],
			'startDate'        => '2026-09-01',
			'timeSpentSeconds' => 5400,
			'billableSeconds'  => 5400,
			'description'      => 'Review',
			'createdAt'        => '2026-09-01T10:00:00.000+0200',
			'attributes'       => ['values' => [['key' => '_Acount_', 'value' => 'ACC1']]],
		];
	}//end worklog()

	/**
	 * Issues known from the issue read need no lookup.
	 *
	 * @return void
	 */
	public function testKnownKeysNeedNoLookup(): void {
		$reader  = new ScriptedSourceReader(answers: []);
		$entries = (new WorklogEntries(reader: $reader))->map(worklogs: [self::worklog(issueId: 10001)], issueKeys: ['10001' => 'PRJ-1']);

		self::assertSame(expected: [], actual: $reader->calls);
		self::assertCount(expectedCount: 1, haystack: $entries);
		self::assertIsArray(actual: $entries[0]);
		self::assertSame(expected: 1.5, actual: $entries[0][0]['hours']);
	}//end testKnownKeysNeedNoLookup()

	/**
	 * Unknown numeric issue ids are looked up once each, by id, for their key only.
	 *
	 * @return void
	 */
	public function testUnknownKeysAreLookedUpOnce(): void {
		$reader   = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['issues' => [['id' => '10002', 'key' => 'PRJ-2']]])]);
		$worklogs = [self::worklog(issueId: 10002), self::worklog(issueId: '10002', id: 4243), self::worklog(issueId: 10001, id: 4244)];
		$entries  = (new WorklogEntries(reader: $reader))->map(worklogs: $worklogs, issueKeys: ['10001' => 'PRJ-1']);

		self::assertCount(expectedCount: 1, haystack: $reader->calls);
		self::assertSame(expected: 'id in (10002)', actual: $reader->calls[0]['query']['jql']);
		self::assertSame(expected: 'key', actual: $reader->calls[0]['query']['fields']);
		self::assertNotNull(actual: $entries[0]);
		self::assertNotNull(actual: $entries[1]);
		self::assertSame(expected: $entries[0][0]['projectId'], actual: $entries[1][0]['projectId']);
	}//end testUnknownKeysAreLookedUpOnce()

	/**
	 * More missing ids than one lookup takes are read in chunks of KEY_LOOKUP_CHUNK.
	 *
	 * @return void
	 */
	public function testLookupIsChunked(): void {
		$reader   = new ScriptedSourceReader(answers: []);
		$worklogs = array_map(static fn (int $n): array => self::worklog(issueId: 20000 + $n, id: $n), range(1, WorklogEntries::KEY_LOOKUP_CHUNK + 1));
		(new WorklogEntries(reader: $reader))->map(worklogs: $worklogs, issueKeys: []);

		self::assertCount(expectedCount: 2, haystack: $reader->calls);
		self::assertSame(expected: 'id in (20101)', actual: $reader->calls[1]['query']['jql']);
	}//end testLookupIsChunked()

	/**
	 * A worklog without a numeric issue id is not looked up and maps without a project; one without a Tempo id is null.
	 *
	 * @return void
	 */
	public function testUnmappableWorklogIsNull(): void {
		$reader  = new ScriptedSourceReader(answers: []);
		$noTempoId = self::worklog(issueId: 10001);
		unset($noTempoId['tempoWorklogId']);
		$worklogs = [self::worklog(issueId: 'not-an-id'), $noTempoId];
		$entries  = (new WorklogEntries(reader: $reader))->map(worklogs: $worklogs, issueKeys: ['10001' => 'PRJ-1']);

		self::assertSame(expected: [], actual: $reader->calls);
		self::assertNull(actual: $entries[0][0]['projectId']);
		self::assertNull(actual: $entries[1]);
	}//end testUnmappableWorklogIsNull()
}//end class
