<?php

/**
 * Tests for JiraCaseRelations.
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

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\JiraTempoSync;

use OCA\Integriq\Service\JiraTempoSync\CaseIndex;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseRelations;
use OCA\Integriq\Service\JiraTempoSync\JiraIds;
use PHPUnit\Framework\TestCase;

/**
 * Parents and links converge with the importer's `keep_known_parents` and `link_relations`.
 */
class JiraCaseRelationsTest extends TestCase {

	/**
	 * One pass over five synthetic issues gives each case what the importer's
	 * two-sided pass gives it (`fixtures/jira-case-relations.json`, generated with
	 * the importer's own functions): Blocks in both directions, Relates and
	 * Duplicate, a parent and a link outside the load dropped, parents first.
	 *
	 * @return void
	 */
	public function testOnePassMatchesTheImporter(): void {
		$fixture   = json_decode((string) file_get_contents(__DIR__ . '/fixtures/jira-case-relations.json'), true);
		$relations = new JiraCaseRelations(index: $this->index(stored: []));
		$pending   = [];
		foreach ($fixture['issues'] as $issue) {
			$pending[self::caseId(issueId: $issue['id'])] = true;
		}

		$order = [];
		$found = [];
		foreach ($relations->parentsFirst(issues: $fixture['issues']) as $issue) {
			$id         = self::caseId(issueId: $issue['id']);
			$order[]    = $id;
			$case       = $relations->add(pair: ['case' => ['@self' => ['id' => $id], 'title' => $issue['key']], 'issue' => $issue], pending: $pending);
			$found[$id] = array_diff_key($case, ['@self' => true, 'title' => true]);
		}

		self::assertSame(expected: $fixture['order'], actual: $order);
		foreach ($fixture['relations'] as $id => $expected) {
			self::assertEquals(expected: $expected, actual: $found[$id], message: $id);
		}
	}//end testOnePassMatchesTheImporter()

	/**
	 * A webhook re-read links to a case that is already stored and drops one that is not.
	 *
	 * @return void
	 */
	public function testAStoredCaseIsLinkedAndAnUnknownOneIsNot(): void {
		$parent    = self::caseId(issueId: '201');
		$relations = new JiraCaseRelations(index: $this->index(stored: [$parent]));
		$issue     = [
			'id'     => '202',
			'fields' => [
				'parent'     => ['id' => '201'],
				'issuelinks' => [
					['id' => '1', 'type' => ['name' => 'Blocks'], 'inwardIssue' => ['id' => '201']],
					['id' => '2', 'type' => ['name' => 'Relates'], 'outwardIssue' => ['id' => '203']],
					['id' => '3', 'type' => ['name' => 'Relates'], 'outwardIssue' => ['id' => '202']],
				],
			],
		];

		$case = $relations->add(pair: ['case' => ['@self' => ['id' => self::caseId(issueId: '202')]], 'issue' => $issue]);

		self::assertSame(expected: $parent, actual: $case['parentCase']);
		self::assertSame(expected: [$parent], actual: $case['blockingCases']);
		self::assertArrayNotHasKey(key: 'associatedCases', array: $case);
	}//end testAStoredCaseIsLinkedAndAnUnknownOneIsNot()

	/**
	 * The case uuid of an issue.
	 *
	 * @param string $issueId The issue id.
	 *
	 * @return string The uuid.
	 */
	private static function caseId(string $issueId): string {
		return (new JiraIds())->uuid(kind: 'case', ident: $issueId);
	}//end caseId()

	/**
	 * An index that knows the given cases.
	 *
	 * @param list<string> $stored The stored case uuids.
	 *
	 * @return CaseIndex The index.
	 */
	private function index(array $stored): CaseIndex {
		$index = $this->createMock(originalClassName: CaseIndex::class);
		$rows = [];
		foreach ($stored as $uuid) {
			$rows[$uuid] = ['id' => $uuid];
		}

		$index->method('find')->willReturnCallback(static fn (string $uuid): ?array => ($rows[$uuid] ?? null));

		return $index;
	}//end index()
}//end class
