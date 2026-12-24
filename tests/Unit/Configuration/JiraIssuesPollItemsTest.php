<?php

/**
 * The Jira poll reads one page at a time in slices and sets the relations in a second pass.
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
 * The Jira poll reads one page at a time in slices, and a second pass sets the relations.
 */
class JiraIssuesPollItemsTest extends TestCase {

	/**
	 * The poll reads the issues one page at a time and hands each page's issues to the upsert.
	 *
	 * A run holds one page whatever the number of pages: the read is the source of a repeat
	 * step that pages by cursor, collects nothing and runs in slices, so a backfill of any
	 * size goes on in new processes from the page it reached.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testThePollReadsAndUpsertsOnePageAtATime(): void {
		$pages = self::nodes()['pages'];
		$body = array_column($pages['config']['body'], null, 'id');

		self::assertSlicedPaging(step: $pages);
		$this->assertSame(expected: 'openconnector.source-paginate', actual: $pages['config']['source']['type']);
		$this->assertSame(expected: 'jira-issues', actual: $pages['config']['source']['config']['synchronization']);
		$this->assertArrayNotHasKey('fields', $pages['config']['source']['config']['variables'], 'the upsert pass reads every field');
		$this->assertSame(expected: ['issues', 'tidy', 'upsert'], actual: array_keys($body));
		$this->assertTrue(condition: $body['upsert']['config']['fanOut']);
		$this->assertTrue(condition: $body['upsert']['config']['keepItems']);
	}//end testThePollReadsAndUpsertsOnePageAtATime()

	/**
	 * After every case is written, a second pass reads the same issues with only their parent and links and sets the relations.
	 *
	 * Nothing per issue is kept across pages: a parent or a linked issue on a later page
	 * exists by the time the second pass reads the page that names it.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testASecondPassSetsTheRelationsOnePageAtATime(): void {
		$links = self::nodes()['links'];
		$body = array_column($links['config']['body'], null, 'id');
		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], self::flow()['edges']);

		self::assertSlicedPaging(step: $links);
		$this->assertSame(expected: 'jira-issues', actual: $links['config']['source']['config']['synchronization'], message: 'the same read, so the same issues and the same cursor');
		$this->assertSame(expected: 'parent,issuelinks,updated', actual: $links['config']['source']['config']['variables']['fields'], message: 'the synchronization reads its cursor field, fields.updated, from every record');
		$this->assertSame(expected: ['links-issues', 'links-tidy', 'relations'], actual: array_keys($body));
		$this->assertSame(expected: 'jira-issue-relations', actual: $body['relations']['config']['flow']);
		$this->assertFalse(condition: $body['relations']['config']['fanOut']);
		$this->assertContains(needle: 'pages>links', haystack: $edges);
		$this->assertContains(needle: 'links>now', haystack: $edges);
	}//end testASecondPassSetsTheRelationsOnePageAtATime()

	/**
	 * The synchronization reads every field unless a step names fewer.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testTheReadNamesItsFieldsThroughAVariable(): void {
		$sync = json_decode((string)file_get_contents(__DIR__ . '/../../../configurations/atlassian-jira-tempo/synchronizations/jira-issues.json'), true);

		$this->assertSame(expected: "{{ variables.fields|default('*all') }}", actual: $sync['sourceConfig']['query']['fields']);
	}//end testTheReadNamesItsFieldsThroughAVariable()

	/**
	 * The relations flow names its own case, so it writes the right case from the poll and from the webhook.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testTheRelationsFlowNamesItsOwnCase(): void {
		$flow = json_decode((string)file_get_contents(__DIR__ . '/../../../configurations/atlassian-jira-tempo/flows/jira-issue-relations.json'), true);
		$nodes = array_column($flow['nodes'], null, 'id');
		$candidates = json_decode((string)file_get_contents(__DIR__ . '/../../../configurations/atlassian-jira-tempo/mappings/jira-case-relation-candidates.json'), true);

		$this->assertSame(expected: '{{rel.caseUuid}}', actual: $nodes['relations-write']['config']['match'][0]['value']);
		$this->assertSame(expected: "{{ uuidFor('jira:case:' ~ issue.id, 'url') }}", actual: $candidates['mapping']['caseUuid']);
		$this->assertSame(
			expected: ['relationsUnresolved', 'relationsOfUnstoredCases'],
			actual: array_keys($nodes['existing']['config']['count']),
			message: 'what could not be set is counted, not hidden'
		);
		$this->assertSame(expected: '{{rel.lookup}}', actual: $nodes['existing-read']['config']['filters']['id']);
		$this->assertSame(
			expected: ['map' => [['var' => 'json.found'], ['var' => 'id']]],
			actual: $nodes['existing']['config']['compute']['existing'],
			message: 'inside map an expression reads the found object itself: its id, not json.uuid, which is always empty'
		);
		$this->assertSame(expected: 'caseMissing', actual: $nodes['relations-write']['config']['skipWhen'], message: 'a case that is not stored is not written to');
	}//end testTheRelationsFlowNamesItsOwnCase()

	/**
	 * Only the poll reads through the issues cursor, so the webhook and the reconciles run beside a paused backfill without touching it.
	 *
	 * The schedule does not start the poll while its previous run is paused (OpenRegister skips
	 * a due flow whose run is active, a suspended one included). Every other flow may run at the
	 * same time, and none of them proposes a cursor for the `jira-issues` synchronization.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testOnlyThePollReadsThroughTheIssuesCursor(): void {
		$readers = [];
		foreach (glob(__DIR__ . '/../../../configurations/atlassian-jira-tempo/flows/*.json') as $path) {
			$flow = json_decode((string)file_get_contents($path), true);
			if (in_array('jira-issues', self::reads(nodes: $flow['nodes']), true) === true) {
				$readers[] = (string)$flow['slug'];
			}
		}

		$this->assertSame(expected: ['jira-issues-poll'], actual: $readers);
	}//end testOnlyThePollReadsThroughTheIssuesCursor()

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
		self::assertGreaterThan(expected: 0, actual: $step['config']['passesPerRun']);
		self::assertLessThanOrEqual(expected: 900, actual: $step['config']['maxSecondsPerRun']);
		self::assertGreaterThanOrEqual(expected: 10000, actual: $step['config']['maxIterations']);
	}//end assertSlicedPaging()

	/**
	 * The poll's flow document.
	 *
	 * @return array The flow.
	 */
	private static function flow(): array {
		return json_decode((string)file_get_contents(__DIR__ . '/../../../configurations/atlassian-jira-tempo/flows/jira-issues-poll.json'), true);
	}//end flow()

	/**
	 * The poll's top-level steps by id.
	 *
	 * @return array<string, array> The steps.
	 */
	private static function nodes(): array {
		return array_column(self::flow()['nodes'], null, 'id');
	}//end nodes()
}//end class
