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
		'embedded'            => ['facts'],
		'fetched'             => ['facts'],
		'note-parts-embedded' => ['facts', 'note'],
		'note-parts-fetched'  => ['facts', 'note'],
		'follower-each'       => ['facts'],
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
	 * A note step reads its case, the note and the part; the follow step reads its case.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testTheStepsAfterTheSplitsReadOnlyWhatIsKept(): void {
		$nodes = array_column(self::flow()['nodes'], null, 'id');
		$reads = [
			'note-embedded' => ['facts', 'note', 'part'],
			'note-fetched'  => ['facts', 'note', 'part'],
			'follow'        => ['facts'],
		];

		foreach ($reads as $id => $allowed) {
			preg_match_all('/\{\{\s*([a-zA-Z_]+)\./', (string)json_encode($nodes[$id]['config']), $found);
			$this->assertSame(expected: [], actual: array_values(array_diff(array_unique($found[1]), $allowed)), message: $id);
		}
	}//end testTheStepsAfterTheSplitsReadOnlyWhatIsKept()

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
