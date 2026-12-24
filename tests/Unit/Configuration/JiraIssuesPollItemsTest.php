<?php

/**
 * The Jira poll reads one page at a time and hands its relations one slim item per issue.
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
 * The Jira poll reads one page at a time, and its relations get one slim item per issue after every page.
 */
class JiraIssuesPollItemsTest extends TestCase {

	/**
	 * The poll reads the issues one page at a time and hands each page's issues to the upsert.
	 *
	 * A run holds one page whatever the number of pages: the read is the source of a repeat
	 * step that pages by cursor, and the explode and the upsert are its body.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testThePollReadsAndUpsertsOnePageAtATime(): void {
		$pages = self::nodes()['pages'];
		$body = array_column($pages['config']['body'], null, 'id');

		$this->assertSame(expected: 'openregister.iterate', actual: $pages['type']);
		$this->assertSame(expected: 'cursor', actual: $pages['config']['paging']);
		$this->assertSame(expected: 'openconnector.source-paginate', actual: $pages['config']['source']['type']);
		$this->assertSame(expected: 'jira-issues', actual: $pages['config']['source']['config']['synchronization']);
		$this->assertSame(expected: ['issues', 'tidy', 'upsert', 'relation-fields', 'relation-tidy'], actual: array_keys($body));
		$this->assertTrue(condition: $body['upsert']['config']['fanOut']);
		$this->assertTrue(condition: $body['upsert']['config']['keepItems']);
	}//end testThePollReadsAndUpsertsOnePageAtATime()

	/**
	 * The relations run once, after every page, over one slim item per issue.
	 *
	 * Each pass leaves only what the relations read (the issue id, key, parent and links),
	 * so the items the repeat step gathers stay small, and a link to an issue on a later
	 * page is still set: the relations step runs when every case is written.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testTheRelationsGetOneSlimItemPerIssueAfterEveryPage(): void {
		$body = array_column(self::nodes()['pages']['config']['body'], null, 'id');
		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], self::flow()['edges']);

		$this->assertSame(
			expected: ['relationIssue.id', 'relationIssue.key', 'relationIssue.fields.parent', 'relationIssue.fields.issuelinks'],
			actual: array_keys($body['relation-fields']['config']['compute'])
		);
		$this->assertSame(expected: ['issue'], actual: $body['relation-tidy']['config']['remove']);
		$this->assertSame(expected: ['relationIssue' => 'issue'], actual: $body['relation-tidy']['config']['rename']);
		$this->assertContains(needle: 'pages>relations', haystack: $edges);
		$this->assertSame(expected: 'openregister.sub-flow', actual: self::nodes()['relations']['type']);
		$this->assertFalse(condition: self::nodes()['relations']['config']['fanOut']);
	}//end testTheRelationsGetOneSlimItemPerIssueAfterEveryPage()

	/**
	 * The relations mappings read nothing of the issue beyond what the slim item keeps.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testTheRelationMappingsReadOnlyTheSlimFields(): void {
		foreach (['jira-case-relation-candidates', 'jira-case-relations'] as $slug) {
			$mapping = (string)file_get_contents(__DIR__ . '/../../../configurations/atlassian-jira-tempo/mappings/' . $slug . '.json');
			preg_match_all('/(?<![\\w.])issue\\.[A-Za-z_.]+/', $mapping, $paths);
			$this->assertNotEmpty($paths[0], $slug . ' reads the issue');
			foreach (array_unique($paths[0]) as $path) {
				$this->assertMatchesRegularExpression('/^issue\\.(id|key|fields\\.parent|fields\\.issuelinks)\\b/', $path, $slug . ' reads ' . $path);
			}
		}
	}//end testTheRelationMappingsReadOnlyTheSlimFields()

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
