<?php

/**
 * The follow-ups of a written case: notes, and watchers unless switched off.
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

use DateTimeImmutable;
use OCA\Integriq\Service\JiraTempoSync\CaseFollowUps;
use OCA\Integriq\Service\JiraTempoSync\FollowSink;
use OCA\Integriq\Service\JiraTempoSync\NoteSink;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-015: with `watchers` off a written case gets its notes and no follow.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
 */
class CaseFollowUpsTest extends TestCase {
	/**
	 * Watchers off: the watcher list is never read and nobody follows.
	 *
	 * @return void
	 */
	public function testWatchersOffFollowsNobody(): void {
		$reader  = new ScriptedSourceReader(answers: []);
		$follows = $this->createMock(originalClassName: FollowSink::class);
		$follows->expects($this->never())->method('follow');
		$notes = $this->createMock(originalClassName: NoteSink::class);
		$notes->expects($this->once())->method('post')->with('case-uuid', $this->callback(fn (array $note): bool => $note['author'] === 'alice'));
		$issue = [
			'id'     => '10001',
			'fields' => [
				'watches' => ['watchCount' => 3],
				'comment' => ['total' => 1, 'comments' => [['id' => '1', 'author' => ['accountId' => 'acc-1'], 'created' => '2026-12-20T09:59:00.000+0100', 'body' => 'New']]],
			],
		];
		$settings = ['dryRun' => false, 'watchers' => false, 'userMap' => ['acc-1' => 'alice'], 'cases' => ['register' => 'dossiq', 'schema' => 'case']];

		$settings = (['after' => new DateTimeImmutable('2026-12-01T00:00:00Z')] + $settings);
		$pass     = (new CaseFollowUps(notes: $notes, follows: $follows))->pass(reader: $reader, settings: $settings);
		$pass->written(issue: $issue, case: ['@self' => ['id' => 'case-uuid']]);

		self::assertSame(expected: [], actual: $reader->calls);
		self::assertSame(
			expected: ['notes' => ['posted' => 1, 'failed' => 0], 'watchers' => ['followed' => 0, 'present' => 0, 'refused' => 0, 'failed' => 0]],
			actual: $pass->counts()
		);
	}//end testWatchersOffFollowsNobody()
}//end class
