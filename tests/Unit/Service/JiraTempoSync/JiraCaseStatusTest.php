<?php

/**
 * Tests for JiraCaseStatus and JiraStatusCategories.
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

use OCA\Integriq\Service\JiraTempoSync\JiraCaseStatus;
use OCA\Integriq\Service\JiraTempoSync\JiraIssueCaseMapper;
use OCA\Integriq\Service\JiraTempoSync\JiraIssuePager;
use OCA\Integriq\Service\JiraTempoSync\JiraStatusCategories;
use PHPUnit\Framework\TestCase;

/**
 * The case status and its history converge with the importer's `cases.py`.
 */
class JiraCaseStatusTest extends TestCase {

	/**
	 * The importer's own output for a synthetic changelog (`fixtures/jira-status-history.json`,
	 * generated with `cases.status_history` and `json.dumps(history, ensure_ascii=False)`):
	 * out-of-order histories, mixed offsets, an unmapped author, a change that keeps the
	 * package status and a change to a status of unknown category.
	 *
	 * @return void
	 */
	public function testTheHistoryIsTheImportersText(): void {
		$fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/jira-status-history.json'), true);

		$lookups = ['userMap' => $fixture['userMap'], 'categories' => $fixture['categories']];
		$fields  = (new JiraCaseStatus())->fields(issue: $fixture['issue'], lookups: $lookups);

		self::assertSame(
			expected: [
				'status'                 => $fixture['status'],
				'statusHistory'          => $fixture['statusHistory'],
				'currentStatusEnteredAt' => $fixture['currentStatusEnteredAt'],
			],
			actual: $fields
		);
	}//end testTheHistoryIsTheImportersText()

	/**
	 * The status by name where the package is finer, else by category, else Nieuw.
	 *
	 * @return void
	 */
	public function testTheStatusFollowsNameThenCategory(): void {
		self::assertSame(expected: JiraCaseStatus::IN_REVIEW, actual: JiraCaseStatus::packageStatus(name: ' Te deployen ', category: 'indeterminate'));
		self::assertSame(expected: JiraCaseStatus::BY_CATEGORY['done'], actual: JiraCaseStatus::packageStatus(name: 'Klaar', category: 'done'));
		self::assertNull(actual: JiraCaseStatus::packageStatus(name: 'Mystery', category: null));

		$fields = (new JiraCaseStatus())->fields(issue: ['fields' => ['status' => ['name' => 'Mystery']]], lookups: ['userMap' => []]);

		self::assertSame(expected: ['status' => JiraCaseStatus::BY_CATEGORY['new']], actual: $fields);
	}//end testTheStatusFollowsNameThenCategory()

	/**
	 * Without a changelog only the status is written, so a read without `expand` keeps the stored history.
	 *
	 * @return void
	 */
	public function testNoChangelogWritesNoHistory(): void {
		$status = ['id' => '3', 'name' => 'In Progress', 'statusCategory' => ['key' => 'indeterminate']];
		$issue  = ['fields' => ['created' => '2026-03-02T09:00:00.000+0100', 'status' => $status]];

		$fields = (new JiraCaseStatus())->fields(issue: $issue, lookups: ['userMap' => []]);

		self::assertSame(expected: ['status' => JiraCaseStatus::BY_CATEGORY['indeterminate']], actual: $fields);
	}//end testNoChangelogWritesNoHistory()

	/**
	 * An issue never moved starts and stays in its current status; its own category is known without the list.
	 *
	 * @return void
	 */
	public function testAnUnmovedIssueHasOneEntry(): void {
		$issue = [
			'fields'    => [
				'created' => '2026-03-02T09:00:00.000+0100',
				'creator' => ['accountId' => 'acc-1'],
				'status'  => ['id' => '3', 'name' => 'Bezig', 'statusCategory' => ['key' => 'indeterminate']],
			],
			'changelog' => ['histories' => []],
		];

		$fields = (new JiraCaseStatus())->fields(issue: $issue, lookups: ['userMap' => ['acc-1' => 'alice']]);

		self::assertSame(
			expected: '[{"status": "deda0675-65ac-5f9d-a61a-c956ac409d44", "enteredAt": "2026-03-02T09:00:00.000+01:00", '
				. '"actor": "alice", "jiraStatus": "Bezig"}]',
			actual: $fields['statusHistory']
		);
		self::assertSame(expected: '2026-03-02T09:00:00.000+01:00', actual: $fields['currentStatusEnteredAt']);
	}//end testAnUnmovedIssueHasOneEntry()

	/**
	 * The case carries the status fields; the issue read asks Jira for the changelog.
	 *
	 * @return void
	 */
	public function testTheCaseCarriesTheStatusAndThePagerExpandsTheChangelog(): void {
		$fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/jira-status-history.json'), true);

		$mapper = new JiraIssueCaseMapper(
			site: 'https://example.atlassian.net',
			caseType: 'ct',
			userMap: $fixture['userMap'],
			categories: $fixture['categories']
		);
		$case = $mapper->caseFor(issue: $fixture['issue']);

		self::assertSame(expected: $fixture['status'], actual: $case['status']);
		self::assertSame(expected: $fixture['statusHistory'], actual: $case['statusHistory']);

		$reader = new ScriptedSourceReader(answers: [ScriptedSourceReader::ok(body: ['issues' => [], 'isLast' => true])]);
		(new JiraIssuePager(reader: $reader))->fetch(jql: 'id = 10001', options: ['expand' => 'changelog']);

		self::assertSame(expected: 'changelog', actual: $reader->calls[0]['query']['expand']);
	}//end testTheCaseCarriesTheStatusAndThePagerExpandsTheChangelog()

	/**
	 * The status list becomes id => category; a failed read is an empty map.
	 *
	 * @return void
	 */
	public function testTheStatusCategoriesAreRead(): void {
		$reader = new ScriptedSourceReader(
			answers: [
				ScriptedSourceReader::ok(
					body: [
						['id' => '3', 'statusCategory' => ['key' => 'indeterminate']],
						['id' => '10003', 'statusCategory' => ['key' => 'done']],
						['id' => '7'],
					]
				),
				['status' => 500, 'body' => [], 'retryAfter' => null, 'error' => 'Jira answered 500.'],
			]
		);

		self::assertSame(expected: ['3' => 'indeterminate', '10003' => 'done'], actual: (new JiraStatusCategories())->read(reader: $reader));
		self::assertSame(expected: JiraStatusCategories::ENDPOINT, actual: $reader->calls[0]['endpoint']);
		self::assertSame(expected: [], actual: (new JiraStatusCategories())->read(reader: $reader));
	}//end testTheStatusCategoriesAreRead()
}//end class
