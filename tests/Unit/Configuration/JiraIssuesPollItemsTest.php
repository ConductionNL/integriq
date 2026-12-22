<?php

/**
 * The Jira poll hands its relations one item per issue.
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
 * The upsert sub-flow ends with one item per follower; the relations must get the issues.
 */
class JiraIssuesPollItemsTest extends TestCase {

	/**
	 * The upsert step keeps its own items, so the relations step after it gets one item per issue.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/tasks.md
	 */
	public function testTheRelationsGetOneItemPerIssue(): void {
		$flow = json_decode((string)file_get_contents(__DIR__ . '/../../../configurations/atlassian-jira-tempo/flows/jira-issues-poll.json'), true);
		$nodes = array_column($flow['nodes'], null, 'id');
		$edges = array_map(static fn (array $edge): string => $edge['from'] . '>' . $edge['to'], $flow['edges']);

		$this->assertSame(expected: 'openregister.sub-flow', actual: $nodes['upsert']['type']);
		$this->assertTrue(condition: $nodes['upsert']['config']['fanOut']);
		$this->assertTrue(condition: $nodes['upsert']['config']['keepItems']);
		$this->assertContains(needle: 'tidy>upsert', haystack: $edges);
		$this->assertContains(needle: 'upsert>relations', haystack: $edges);
	}//end testTheRelationsGetOneItemPerIssue()
}//end class
