<?php

/**
 * The comments and watchers of an issue are handed on without the issue itself.
 *
 * @category  Test
 * @package   OCA\Integriq\Tests\Unit\Configuration
 * @author    Conduction Development Team <dev@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @version   GIT: <git-id>
 * @link      https://conduction.nl
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Configuration;

use PHPUnit\Framework\TestCase;

/**
 * Every list `jira-issue-children` splits carries only the fields its later steps read.
 */
class JiraIssueChildrenKeepTest extends TestCase {

	/**
	 * What each split keeps: the case it writes to, and after the mapping the note it posts.
	 */
	private const KEEP = [
		'embedded'      => ['facts'],
		'fetched'       => ['facts'],
		'note-parts'    => ['facts', 'note'],
		'follower-each' => ['facts'],
	];

	/**
	 * No split hands the whole issue to every comment, part or follower.
	 *
	 * Splitting with the whole record copied the issue (with its changelog and comments) onto
	 * each comment and each part. A real issue of 700 KB with 25 comments, split into 57 parts,
	 * took one request from 30 MB to 450 MB, and a backfill died on it at 512 MB.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testEverySplitKeepsOnlyWhatItsLaterStepsRead(): void {
		$splits = [];
		foreach (self::flow()['nodes'] as $node) {
			if ($node['type'] === 'openregister.explode') {
				$splits[$node['id']] = ($node['config']['keep'] ?? null);
			}
		}

		ksort($splits);
		$expected = self::KEEP;
		ksort($expected);

		$this->assertSame(expected: $expected, actual: $splits);
	}//end testEverySplitKeepsOnlyWhatItsLaterStepsRead()

	/**
	 * The steps after the splits read nothing outside what the splits keep.
	 *
	 * A note step reads its case, the note, the part and the part's contract; the follow step reads its case.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testTheStepsAfterTheSplitsReadOnlyWhatIsKept(): void {
		$nodes = array_column(self::flow()['nodes'], null, 'id');
		$reads = [
			'note'   => ['facts', 'note', 'noteContract', 'part'],
			'follow' => ['facts'],
		];

		foreach ($reads as $id => $allowed) {
			preg_match_all('/\{\{\s*([a-zA-Z_]+)\./', (string)json_encode($nodes[$id]['config']), $found);
			$this->assertSame(expected: [], actual: array_values(array_diff(array_unique($found[1]), $allowed)), message: $id);
		}
	}//end testTheStepsAfterTheSplitsReadOnlyWhatIsKept()

	/**
	 * A synced comment's note holds no Jira id: a `jira-comments` contract links the comment to it.
	 *
	 * The note step deduplicates on the note id the part's contract names, writes no external id
	 * and no Jira account id, and the contract is committed with the note it posted.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/notes-by-contract/specs/integrations/spec.md
	 */
	public function testACommentsNoteHoldsNoJiraIdAndAContractLinksIt(): void {
		$flow  = self::flow();
		$nodes = array_column($flow['nodes'], null, 'id');

		$contract = $nodes['note-contract'];
		$this->assertSame(expected: 'openconnector.contract', actual: $contract['type']);
		$this->assertSame(expected: 'jira-comments', actual: $contract['config']['synchronization']);
		$this->assertSame(expected: 'part.externalId', actual: $contract['config']['idPosition']);

		$note = $nodes['note']['config'];
		$this->assertSame(expected: 'noteId', actual: $note['dedupe']);
		$this->assertSame(expected: '{{noteContract.targetId}}', actual: $note['noteId']);
		$this->assertArrayNotHasKey(key: 'externalId', array: $note);
		$this->assertArrayNotHasKey(key: 'originalAuthorId', array: $note['metadata']);
		$this->assertArrayNotHasKey(key: 'jiraCommentId', array: $note['metadata']);

		$commit = $nodes['note-commit']['config'];
		$this->assertSame(expected: 'openconnector.contract-commit', actual: $nodes['note-commit']['type']);
		$this->assertSame(expected: 'noteContract', actual: $commit['contractPosition']);
		$this->assertSame(expected: '_note.noteId', actual: $commit['targetIdPosition']);
		$this->assertSame(expected: 'note.originalAuthorId', actual: $commit['originKeyPosition']);

		$path = array_map(static fn(array $edge): string => $edge['from'].'>'.$edge['to'], $flow['edges']);
		$this->assertContains(needle: 'note-parts>note-contract', haystack: $path);
		$this->assertContains(needle: 'note-contract>note', haystack: $path);
		$this->assertContains(needle: 'note>note-commit', haystack: $path);
		$this->assertNotContains(needle: 'note-parts>note', haystack: $path);
	}//end testACommentsNoteHoldsNoJiraIdAndAContractLinksIt()

	/**
	 * The shipped `jira-issue-children` flow.
	 *
	 * @return array
	 */
	private static function flow(): array {
		$path = dirname(__DIR__, 3) . '/configurations/atlassian-jira-tempo/flows/jira-issue-children.json';

		return json_decode((string)file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
	}//end flow()
}//end class
