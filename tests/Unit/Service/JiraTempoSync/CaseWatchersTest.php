<?php

/**
 * Jira watchers follow the synced case.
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

use OCA\Integriq\Service\JiraTempoSync\CaseWatchers;
use OCA\Integriq\Service\JiraTempoSync\FollowSink;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * REQ-JTS-015: the issue's watchers in the user map follow its case, as the importer's case_watchers gives them.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
 */
class CaseWatchersTest extends TestCase {
	/**
	 * The case every test follows.
	 */
	private const CASE = ['register' => 'dossiq', 'schema' => 'case', 'id' => 'case-uuid'];

	/**
	 * Mapped watchers follow in Jira's order, each once; unknown accounts and junk rows are left out.
	 * Expected value from the importer: cases.case_watchers(...) == ['bob', 'alice'].
	 *
	 * @return void
	 */
	public function testMappedWatchersFollowInJiraOrderEachOnce(): void {
		$reader  = self::watchers();
		$follows = $this->createMock(originalClassName: FollowSink::class);
		$seen    = [];
		$follows->method('follow')->willReturnCallback(
			function (array $case, string $userId) use (&$seen): string {
				$seen[] = [$case['id'], $userId];
				return ($userId === 'alice') ? 'present' : 'followed';
			}
		);

		$counts = self::watching(reader: $reader, follows: $follows, dryRun: false)->sync(issue: self::issue(count: 4), case: self::CASE);

		self::assertSame(expected: [['case-uuid', 'bob'], ['case-uuid', 'alice']], actual: $seen);
		self::assertSame(expected: ['followed' => 1, 'present' => 1, 'refused' => 0, 'failed' => 0], actual: $counts);
		self::assertSame(expected: '/rest/api/3/issue/10001/watchers', actual: $reader->calls[0]['endpoint']);
	}//end testMappedWatchersFollowInJiraOrderEachOnce()

	/**
	 * An issue nobody watches, or without a watch count, reads nothing.
	 *
	 * @return void
	 */
	public function testNoWatchCountReadsNothing(): void {
		$reader  = new ScriptedSourceReader(answers: []);
		$follows = $this->createMock(originalClassName: FollowSink::class);
		$follows->expects($this->never())->method('follow');
		$watch   = self::watching(reader: $reader, follows: $follows, dryRun: false);

		self::assertSame(expected: [], actual: $watch->users(issue: self::issue(count: 0)));
		self::assertSame(expected: [], actual: $watch->users(issue: ['id' => '10001', 'fields' => []]));
		self::assertSame(expected: [], actual: $reader->calls);
	}//end testNoWatchCountReadsNothing()

	/**
	 * A failed watcher read follows nobody and counts as failed.
	 *
	 * @return void
	 */
	public function testAFailedReadCountsAsFailed(): void {
		$reader  = new ScriptedSourceReader(answers: [['status' => 500, 'body' => [], 'retryAfter' => null, 'error' => 'The source answered HTTP 500.']]);
		$follows = $this->createMock(originalClassName: FollowSink::class);
		$follows->expects($this->never())->method('follow');

		$counts = self::watching(reader: $reader, follows: $follows, dryRun: false)->sync(issue: self::issue(count: 2), case: self::CASE);

		self::assertSame(expected: ['followed' => 0, 'present' => 0, 'refused' => 0, 'failed' => 1], actual: $counts);
	}//end testAFailedReadCountsAsFailed()

	/**
	 * A dry run only looks: a present follow counts as present, the rest as would-follow; a throw counts as failed.
	 *
	 * @return void
	 */
	public function testADryRunWritesNothing(): void {
		$follows = $this->createMock(originalClassName: FollowSink::class);
		$follows->expects($this->never())->method('follow');
		$follows->method('follows')->willReturnCallback(
			function (string $caseUuid, string $userId): bool {
				if ($userId === 'bob') {
					throw new RuntimeException('down');
				}

				return true;
			}
		);

		$counts = self::watching(reader: self::watchers(), follows: $follows, dryRun: true)->sync(issue: self::issue(count: 4), case: self::CASE);

		self::assertSame(expected: ['followed' => 0, 'present' => 1, 'refused' => 0, 'failed' => 1], actual: $counts);
	}//end testADryRunWritesNothing()

	/**
	 * A dry run counts a user who does not follow yet as followed.
	 *
	 * @return void
	 */
	public function testADryRunCountsWouldFollow(): void {
		$follows = $this->createMock(originalClassName: FollowSink::class);
		$follows->method('follows')->willReturn(false);

		$counts = self::watching(reader: self::watchers(), follows: $follows, dryRun: true)->sync(issue: self::issue(count: 4), case: self::CASE);

		self::assertSame(expected: 2, actual: $counts['followed']);
	}//end testADryRunCountsWouldFollow()

	/**
	 * The watcher sync under test, with a synthetic user map.
	 *
	 * @param ScriptedSourceReader $reader  The reader.
	 * @param FollowSink           $follows The follows.
	 * @param bool                 $dryRun  Count only.
	 *
	 * @return CaseWatchers The sync.
	 */
	private static function watching(ScriptedSourceReader $reader, FollowSink $follows, bool $dryRun): CaseWatchers {
		return new CaseWatchers(reader: $reader, follows: $follows, userMap: ['acc-1' => 'alice', 'acc-2' => 'bob'], dryRun: $dryRun);
	}//end watching()

	/**
	 * A recorded watcher answer, synthetic.
	 *
	 * @return ScriptedSourceReader The reader.
	 */
	private static function watchers(): ScriptedSourceReader {
		return new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(
					body: [
						'watchCount' => 4,
						'watchers'   => [
							['accountId' => 'acc-2'],
							['accountId' => 'acc-ext', 'displayName' => 'Ex'],
							['accountId' => 'acc-1'],
							['accountId' => 'acc-2'],
							'junk',
						],
					]
				),
			]
		);
	}//end watchers()

	/**
	 * An issue with a watch count.
	 *
	 * @param int $count The watch count.
	 *
	 * @return array<string, mixed> The issue.
	 */
	private static function issue(int $count): array {
		return ['id' => '10001', 'key' => 'ABC-12', 'fields' => ['watches' => ['watchCount' => $count]]];
	}//end issue()
}//end class
