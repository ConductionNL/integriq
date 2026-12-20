<?php

/**
 * Jira comments become notes on the synced case.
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
use OCA\Integriq\Service\JiraTempoSync\CaseNotes;
use OCA\Integriq\Service\JiraTempoSync\NoteSink;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-007: comments become notes; only comments created after the previous complete read.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
 */
class CaseNotesTest extends TestCase {
	/**
	 * An issue with more comments than the search embeds reads the comment endpoint.
	 *
	 * @return void
	 */
	public function testMoreCommentsThanEmbeddedAreReadPageByPage(): void {
		$reader = new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(
					body: [
						'total'    => 3,
						'comments' => [self::comment(id: 1, created: '2026-12-01T10:00:00Z'), self::comment(id: 2, created: '2026-12-02T10:00:00Z')],
					]
				),
				ScriptedSourceReader::ok(body: ['total' => 3, 'comments' => [self::comment(id: 3, created: '2026-12-03T10:00:00Z')]]),
			]
		);
		$sink   = $this->createMock(originalClassName: NoteSink::class);
		$sink->expects($this->exactly(count: 2))->method('post');
		$issue  = ['id' => '10001', 'fields' => ['comment' => ['total' => 3, 'comments' => [self::comment(id: 1, created: '2026-12-01T10:00:00Z')]]]];

		$counts = (new CaseNotes(reader: $reader, sink: $sink))->sync(
			issue: $issue,
			target: [
				'caseUuid' => 'case-uuid',
				'after' => new DateTimeImmutable('2026-12-01T12:00:00Z'),
				'userMap' => [],
				'dryRun' => false,
			]
		);

		self::assertSame(expected: ['posted' => 2, 'failed' => 0], actual: $counts);
		self::assertSame(expected: '/rest/api/3/issue/10001/comment', actual: $reader->calls[0]['endpoint']);
		self::assertSame(expected: 2, actual: $reader->calls[1]['query']['startAt']);
	}//end testMoreCommentsThanEmbeddedAreReadPageByPage()

	/**
	 * A failed comment page posts nothing and counts as failed.
	 *
	 * @return void
	 */
	public function testAFailedCommentPageCountsAsFailed(): void {
		$reader = new ScriptedSourceReader(answers: [['status' => 500, 'body' => [], 'retryAfter' => null, 'error' => 'The source answered HTTP 500.']]);
		$sink   = $this->createMock(originalClassName: NoteSink::class);
		$sink->expects($this->never())->method('post');
		$issue  = ['id' => '10001', 'fields' => ['comment' => ['total' => 5, 'comments' => []]]];

		$after  = new DateTimeImmutable('2026-01-01T00:00:00Z');
		$counts = (new CaseNotes(reader: $reader, sink: $sink))->sync(
			issue: $issue,
			target: [
				'caseUuid' => 'c',
				'after' => $after,
				'userMap' => [],
				'dryRun' => false,
			]
		);

		self::assertSame(expected: ['posted' => 0, 'failed' => 1], actual: $counts);
	}//end testAFailedCommentPageCountsAsFailed()

	/**
	 * A synthetic comment.
	 *
	 * @param int    $id      The id.
	 * @param string $created When it was created.
	 *
	 * @return array<string, mixed> The comment.
	 */
	private static function comment(int $id, string $created): array {
		return ['id' => (string)$id, 'created' => $created, 'body' => 'Synthetic comment ' . $id];
	}//end comment()
}//end class
