<?php

/**
 * Tests for CaseFollowUpPass.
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

use DateTimeImmutable;
use OCA\Integriq\Service\JiraTempoSync\CaseFollowUpPass;
use OCA\Integriq\Service\JiraTempoSync\CaseNotes;
use OCA\Integriq\Service\JiraTempoSync\CaseWatchers;
use OCA\Integriq\Service\JiraTempoSync\FollowSink;
use OCA\Integriq\Service\JiraTempoSync\NoteSink;
use PHPUnit\Framework\TestCase;

/**
 * After a case is written or delivered, its new comments become notes and its watchers follow it; the pass sums the counts.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
 */
class CaseFollowUpPassTest extends TestCase {
	private const SETTINGS = ['dryRun' => false, 'userMap' => ['acc-1' => 'alice'], 'cases' => ['register' => 'dossiq', 'schema' => 'case']];

	/**
	 * A Jira issue with one embedded comment and one watcher.
	 *
	 * @return array<string, mixed>
	 */
	private static function issue(): array {
		$comment = ['id' => '1', 'created' => '2026-12-02T10:00:00Z', 'body' => 'Synthetic comment 1'];
		return ['id' => '10001', 'fields' => ['comment' => ['total' => 1, 'comments' => [$comment]], 'watches' => ['watchCount' => 1]]];
	}//end issue()

	/**
	 * A watcher reader that answers the issue's one watcher, `acc-1`, once per call.
	 *
	 * @param int $calls How many watcher reads to answer.
	 *
	 * @return ScriptedSourceReader
	 */
	private static function watcherReader(int $calls): ScriptedSourceReader {
		return new ScriptedSourceReader(answers: array_fill(0, $calls, ScriptedSourceReader::ok(body: ['watchers' => [['accountId' => 'acc-1']]])));
	}//end watcherReader()

	/**
	 * A written case posts its new comment and lets its watcher follow it, under the configured register and schema.
	 *
	 * @return void
	 */
	public function testWrittenPostsNotesAndFollows(): void {
		$sink = $this->createMock(originalClassName: NoteSink::class);
		$sink->expects($this->once())->method('post')->with('case-1', $this->anything());
		$follows = $this->createMock(originalClassName: FollowSink::class);
		$follows->expects($this->exactly(count: 2))->method('follow')
			->with(['register' => 'dossiq', 'schema' => 'case', 'id' => 'case-1'], 'alice')
			->willReturnOnConsecutiveCalls('followed', 'present');

		$pass = new CaseFollowUpPass(
			notes: new CaseNotes(reader: new ScriptedSourceReader(answers: []), sink: $sink),
			watchers: new CaseWatchers(reader: self::watcherReader(calls: 2), follows: $follows, userMap: self::SETTINGS['userMap'], dryRun: false),
			after: new DateTimeImmutable('2026-12-01T00:00:00Z'),
			settings: self::SETTINGS
		);
		$pass->written(issue: self::issue(), case: ['@self' => ['id' => 'case-1']]);
		$pass->delivered(delivery: ['issue' => self::issue(), 'case' => ['@self' => ['id' => 'case-1']], 'comments' => false]);

		self::assertSame(
			expected: [
				'notes' => ['posted' => 1, 'failed' => 0],
				'watchers' => ['followed' => 1, 'present' => 1, 'refused' => 0, 'failed' => 0],
			],
			actual: $pass->counts()
		);
	}//end testWrittenPostsNotesAndFollows()

	/**
	 * A delivery with comments posts the ones the case does not carry yet; without watchers nothing is followed.
	 *
	 * @return void
	 */
	public function testDeliveredWithCommentsAndNoWatchers(): void {
		$sink = $this->createMock(originalClassName: NoteSink::class);
		$sink->method('messages')->willReturn([]);
		$sink->expects($this->once())->method('post');

		$pass = new CaseFollowUpPass(
			notes: new CaseNotes(reader: new ScriptedSourceReader(answers: []), sink: $sink),
			watchers: null,
			after: null,
			settings: self::SETTINGS
		);
		$pass->delivered(delivery: ['issue' => self::issue(), 'case' => ['@self' => ['id' => 'case-2']], 'comments' => true]);

		self::assertSame(
			expected: [
				'notes' => ['posted' => 1, 'failed' => 0],
				'watchers' => ['followed' => 0, 'present' => 0, 'refused' => 0, 'failed' => 0],
			],
			actual: $pass->counts()
		);
	}//end testDeliveredWithCommentsAndNoWatchers()

	/**
	 * Without a dryRun setting the pass only counts: the comment is counted, not posted.
	 *
	 * @return void
	 */
	public function testDryRunIsTheDefault(): void {
		$sink = $this->createMock(originalClassName: NoteSink::class);
		$sink->expects($this->never())->method('post');

		$pass = new CaseFollowUpPass(
			notes: new CaseNotes(reader: new ScriptedSourceReader(answers: []), sink: $sink),
			watchers: null,
			after: null,
			settings: ['userMap' => []]
		);
		$pass->written(issue: self::issue(), case: ['@self' => ['id' => 'case-3']]);

		self::assertSame(expected: ['posted' => 1, 'failed' => 0], actual: $pass->counts()['notes']);
	}//end testDryRunIsTheDefault()
}//end class
