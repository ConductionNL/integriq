<?php

/**
 * The Tempo and GitHub polls read one page at a time in slices.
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
 * `tempo-worklogs-poll` and `github-issues-poll` hold one page at a time, whatever the size of the backfill.
 */
class TempoAndGitHubPollSlicesTest extends TestCase {

	/**
	 * The expression that reads the Tempo slice size from the settings, 2 when they leave it out.
	 *
	 * @var array
	 */
	private const TEMPO_SLICE_SIZE = ['var' => ['json.settings.pollPagesPerSlice', 2]];

	/**
	 * The expression that reads the GitHub slice size from the settings, 5 when they leave it out.
	 *
	 * @var array
	 */
	private const GITHUB_SLICE_SIZE = ['var' => ['json.settings.pollPagesPerSlice', 5]];

	/**
	 * The Tempo poll reads the worklogs one page at a time, upserts each and recomputes the page's leave.
	 *
	 * Each worklog carries only itself: the settings reach the children as a run
	 * constant, so no worklog copies the settings mapping or the page.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testTheTempoPollReadsOnePageAtATime(): void {
		$flow = self::flow(path: 'atlassian-jira-tempo/flows/tempo-worklogs-poll.json');
		$nodes = array_column($flow['nodes'], null, 'id');
		$pages = $nodes['pages'];
		$body = array_column($pages['config']['body'], null, 'id');

		self::assertSlicedPaging(step: $pages);
		$this->assertSame(expected: 'openconnector.source-paginate', actual: $pages['config']['source']['type']);
		$this->assertSame(expected: 'tempo-worklogs', actual: $pages['config']['source']['config']['synchronization']);
		$this->assertSame(expected: ['worklogs', 'upsert', 'leave'], actual: array_keys($body));
		$this->assertFalse(condition: $body['worklogs']['config']['keepRecord'], message: 'a worklog carries only itself');
		$this->assertSame(expected: 'tempo-worklog-upsert', actual: $body['upsert']['config']['flow']);
		$this->assertTrue(condition: $body['upsert']['config']['fanOut']);
		$this->assertTrue(condition: $body['upsert']['config']['keepItems']);
		$this->assertSame(expected: 'tempo-leave', actual: $body['leave']['config']['flow']);
		$this->assertSame(expected: ['guard>slice', 'slice>pages', 'pages>now', 'now>polled'], actual: array_slice(self::edges(flow: $flow), 3));
		$this->assertSame(
			expected: ['pagesPerSlice' => self::TEMPO_SLICE_SIZE],
			actual: $nodes['slice']['config']['compute'],
			message: 'the slice size is a setting, 2 when the mapping leaves it out'
		);
		self::assertTheSettingShips(mapping: 'atlassian-jira-tempo/mappings/jira-tempo-settings.json', pages: '2');
		$this->assertTrue(condition: $nodes['polled']['exit'], message: 'the poll cursor is set after the last slice');
	}//end testTheTempoPollReadsOnePageAtATime()

	/**
	 * The GitHub poll reads the repositories one after the other, one page at a time, each with its own cursor.
	 *
	 * Each issue carries only itself and its repository.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testTheGitHubPollReadsOneRepositoryAfterTheOther(): void {
		$flow = self::flow(path: 'github-issues/flows/github-issues-poll.json');
		$nodes = array_column($flow['nodes'], null, 'id');
		$pages = $nodes['pages'];
		$read = $pages['config']['source'];
		$body = array_column($pages['config']['body'], null, 'id');

		self::assertSlicedPaging(step: $pages);
		$this->assertSame(expected: 'openconnector.source-paginate', actual: $read['type']);
		$this->assertSame(expected: 'github-issues', actual: $read['config']['synchronization']);
		$this->assertSame(expected: '{{ repositoryName }}', actual: $read['config']['cursorKey']);
		$this->assertSame(expected: ['issues', 'issues-only', 'backfill', 'inbound'], actual: array_keys($body));
		$this->assertSame(expected: ['commentsBackfill' => true], actual: $body['backfill']['config']['compute'], message: 'the poll asks the inbound flow for the comments');
		$this->assertSame(expected: 'continue', actual: $read['onError'], message: 'a repository that fails to read is skipped, the others still sync');
		$this->assertArrayNotHasKey(key: 'onError', array: $read['config']);
		$this->assertSame(
			expected: self::GITHUB_SLICE_SIZE,
			actual: $nodes['scope']['config']['compute']['pagesPerSlice'],
			message: 'the slice size is a setting, 5 when the mapping leaves it out'
		);
		$this->assertSame(
			expected: ['settings', 'pagesPerSlice'],
			actual: $nodes['repositories']['config']['keep'],
			message: 'every repository carries the slice size into the repeat step'
		);
		self::assertTheSettingShips(mapping: 'github-issues/mappings/github-issues-settings.json', pages: '5');
		$this->assertSame(expected: ['repositoryName'], actual: $body['issues']['config']['keep'], message: 'an issue carries itself and its repository');
		$this->assertSame(expected: 'github-issue-inbound', actual: $body['inbound']['config']['flow']);
		$this->assertTrue(condition: $body['inbound']['config']['fanOut']);
		$this->assertSame(expected: ['trigger>settings', 'settings>scope', 'scope>repositories', 'repositories>pages'], actual: self::edges(flow: $flow));
		$this->assertTrue(condition: $pages['exit']);
	}//end testTheGitHubPollReadsOneRepositoryAfterTheOther()

	/**
	 * Only the polls read through the worklog and issue cursors, so a webhook or a reconcile beside a paused backfill leaves them alone.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testOnlyThePollsReadThroughTheirCursors(): void {
		$readers = [];
		foreach (glob(dirname(__DIR__, 3) . '/configurations/{atlassian-jira-tempo,github-issues}/flows/*.json', GLOB_BRACE) as $path) {
			$flow = json_decode((string)file_get_contents($path), true);
			foreach (array_intersect(['tempo-worklogs', 'github-issues'], self::reads(nodes: $flow['nodes'])) as $synchronization) {
				$readers[$synchronization][] = (string)$flow['slug'];
			}
		}

		ksort($readers);
		$this->assertSame(expected: ['github-issues' => ['github-issues-poll'], 'tempo-worklogs' => ['tempo-worklogs-poll']], actual: $readers);
	}//end testOnlyThePollsReadThroughTheirCursors()

	/**
	 * The synchronizations a flow's `source-paginate` steps read, repeat steps' sources and bodies included.
	 *
	 * @param array $nodes The steps.
	 *
	 * @return array<int, string> The synchronization slugs.
	 */
	private static function reads(array $nodes): array {
		$reads = [];
		foreach ($nodes as $node) {
			$config = (array)($node['config'] ?? []);
			if (($node['type'] ?? '') === 'openconnector.source-paginate') {
				$reads[] = (string)($config['synchronization'] ?? '');
			}

			$nested = (array)($config['body'] ?? []);
			if (is_array($config['source'] ?? null) === true) {
				$nested[] = $config['source'];
			}

			$reads = [...$reads, ...self::reads(nodes: $nested)];
		}

		return $reads;
	}//end reads()

	/**
	 * A repeat step that pages by cursor, collects nothing and runs in slices.
	 *
	 * @param array $step The step.
	 *
	 * @return void
	 */
	private static function assertSlicedPaging(array $step): void {
		self::assertSame(expected: 'openregister.iterate', actual: $step['type']);
		self::assertSame(expected: 'cursor', actual: $step['config']['paging']);
		self::assertFalse(condition: $step['config']['collect']);
		self::assertSame(
			expected: '{{ pagesPerSlice }}',
			actual: $step['config']['passesPerRun'],
			message: 'the slice size comes from the settings, not the flow'
		);
		self::assertLessThanOrEqual(expected: 900, actual: $step['config']['maxSecondsPerRun']);
		self::assertGreaterThanOrEqual(expected: 10000, actual: $step['config']['maxIterations']);
	}//end assertSlicedPaging()

	/**
	 * The settings mapping ships `pollPagesPerSlice` at a size that fits 512 MB on a full production instance.
	 *
	 * Tempo ships 2 pages of 50 worklogs, the size cloud.conduction.nl runs at; GitHub ships 5 pages of 100 issues.
	 *
	 * @param string $mapping The mapping's path under `configurations/`.
	 * @param string $pages   The shipped number of pages per slice.
	 *
	 * @return void
	 */
	private static function assertTheSettingShips(string $mapping, string $pages): void {
		$document = self::flow(path: $mapping);
		self::assertSame(
			expected: $pages,
			actual: $document['mapping']['pollPagesPerSlice'],
			message: 'a slice must fit 512 MB on a full production instance'
		);
		self::assertSame(expected: 'jsonToArray', actual: $document['cast']['pollPagesPerSlice'], message: 'the setting reaches the flow as a number');
	}//end assertTheSettingShips()

	/**
	 * A flow's edges as `from>to`.
	 *
	 * @param array $flow The flow.
	 *
	 * @return array<int, string> The edges.
	 */
	private static function edges(array $flow): array {
		return array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $flow['edges']);
	}//end edges()

	/**
	 * A package flow or mapping document.
	 *
	 * @param string $path The path under `configurations/`.
	 *
	 * @return array The flow.
	 */
	private static function flow(string $path): array {
		return json_decode((string)file_get_contents(dirname(__DIR__, 3) . '/configurations/' . $path), true, 512, JSON_THROW_ON_ERROR);
	}//end flow()
}//end class
