<?php

/**
 * Jira issues map onto dossiq Issue cases.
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

use OCA\Integriq\Service\JiraTempoSync\AdfText;
use OCA\Integriq\Service\JiraTempoSync\JiraIssueCaseMapper;
use PHPUnit\Framework\TestCase;

/**
 * REQ-JTS-007. The id, the flattened description and the user fallbacks were
 * produced by jira-migration `deterministic_uuid`, `adf_plain` and `map_user` on
 * the same synthetic input.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
 */
class JiraIssueCaseMapperTest extends TestCase {
	/**
	 * A synthetic Jira issue shaped like the REST v3 answer.
	 *
	 * @return array<string,mixed>
	 */
	private static function issue(): array {
		return [
			'id'     => '10001',
			'key'    => 'WOO-589',
			'fields' => [
				'summary'     => 'Zoeken geeft geen resultaten',
				'description' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Stappen']]]]],
				'issuetype'   => ['name' => 'Bug'],
				'priority'    => ['name' => 'Highest'],
				'components'  => [['name' => 'opencatalogi'], ['name' => 'search']],
				'reporter'    => ['accountId' => '557058:abcdef12-3456', 'displayName' => ''],
				'assignee'    => ['accountId' => 'acc-1', 'displayName' => 'Jan de Vries'],
				'status'      => ['statusCategory' => ['key' => 'indeterminate']],
				'labels'      => ['klant', 'woo'],
			],
		];
	}//end issue()

	/**
	 * The case carries the Jira key, the mapped fields and its own id kind.
	 *
	 * @return void
	 */
	public function testAnIssueBecomesACase(): void {
		$mapper = new JiraIssueCaseMapper(
			site: 'https://example.atlassian.net/',
			caseType: 'case-type-1',
			userMap: [],
			definitions: ['externeSleutel' => 'def-key']
		);
		$case = $mapper->caseFor(issue: self::issue());

		$this->assertSame(expected: ['id' => 'c0c3b556-be80-55e8-9b1e-6b33ba7f9c6c', 'keep' => JiraIssueCaseMapper::KEPT_ON_UPDATE], actual: $case['@self']);
		$this->assertSame(expected: 'WOO-589', actual: $case['identifier']);
		$this->assertSame(expected: 'Zoeken geeft geen resultaten', actual: $case['title']);
		$this->assertSame(expected: 'Stappen', actual: $case['description']);
		$this->assertSame(expected: 'case-type-1', actual: $case['caseType']);
		$this->assertSame(
			expected: [
				['propertyDefinition' => 'def-key', 'name' => 'externeSleutel', 'value' => 'WOO-589'],
				['name' => 'type', 'value' => 'bug'],
				['name' => 'prioriteit', 'value' => 'kritiek'],
				['name' => 'component', 'value' => 'opencatalogi'],
				['name' => 'melder', 'value' => 'ex-557058ab'],
				['name' => 'behandelaar', 'value' => 'jan-de-vries'],
				['name' => 'issueUrl', 'value' => 'https://example.atlassian.net/browse/WOO-589'],
				['name' => 'trackerStatus', 'value' => 'in behandeling'],
				['name' => 'publicatieStatus', 'value' => 'nog-niet'],
			],
			actual: $case['properties']
		);
	}//end testAnIssueBecomesACase()

	/**
	 * A mapped user wins over the fallbacks; unknown types and priorities get the defaults.
	 *
	 * @return void
	 */
	public function testMappedUsersAndDefaults(): void {
		$issue = self::issue();
		$issue['fields']['issuetype'] = ['name' => 'Subtaak'];
		unset($issue['fields']['priority'], $issue['fields']['assignee'], $issue['fields']['summary']);

		$userMap = ['557058:abcdef12-3456' => 'jdoe'];
		$case    = (new JiraIssueCaseMapper(site: 'https://example.atlassian.net', caseType: 'ct', userMap: $userMap))->caseFor(issue: $issue);
		$values = array_column($case['properties'], 'value', 'name');

		$this->assertSame(expected: 'WOO-589', actual: $case['title']);
		$this->assertSame(expected: 'taak', actual: $values['type']);
		$this->assertSame(expected: 'normaal', actual: $values['prioriteit']);
		$this->assertSame(expected: 'jdoe', actual: $values['melder']);
		$this->assertArrayNotHasKey(key: 'behandelaar', array: $values);
	}//end testMappedUsersAndDefaults()

	/**
	 * Tags, dates, identifier and sprint equal the importer's cases pipeline
	 * (`issue_to_case` in jira-migration#10) on the same synthetic issue.
	 *
	 * @return void
	 */
	public function testTagsDatesAndIdentifierConvergeWithTheImporter(): void {
		$issue = self::issue();
		$issue['fields']['status']            = ['name' => 'Done', 'statusCategory' => ['key' => 'done']];
		$issue['fields']['resolution']        = ['name' => 'Fixed'];
		$issue['fields']['labels']            = ['klant', 'woo', 'klant'];
		$issue['fields']['created']           = '2026-08-01T09:00:00.000+0200';
		$issue['fields']['resolutiondate']    = '2026-08-15T14:50:20.300+0200';
		$issue['fields']['duedate']           = '2026-08-20';
		$issue['fields']['customfield_10020'] = [['name' => 'Sprint 1'], ['name' => 'Sprint 2']];
		$issue['fields']['customfield_10036'] = ['value' => 'No'];
		$issue['fields']['customfield_10037'] = ['value' => 'Yes'];
		$issue['fields']['customfield_10078'] = ['value' => 'Kickoff'];
		$issue['fields']['customfield_10041'] = [['value' => 'Geen WBSO'], ['value' => 'WBSO 2026']];

		$case   = (new JiraIssueCaseMapper(site: 'https://example.atlassian.net', caseType: 'ct', userMap: []))->caseFor(issue: $issue);
		$values = array_column($case['properties'], 'value', 'name');

		$this->assertSame(expected: 'c0c3b556-be80-55e8-9b1e-6b33ba7f9c6c', actual: $case['@self']['id']);
		$this->assertSame(expected: 'WOO-589', actual: $case['identifier']);
		$this->assertSame(
			expected: [
				'publicatie:nog-niet',
				'klant',
				'woo',
				'component:opencatalogi',
				'component:search',
				'jira-status:Done',
				'jira-resolution:Fixed',
				'quality:Yes',
				'wbso:WBSO 2026',
			],
			actual: $case['tags']
		);
		$this->assertSame(expected: '2026-08-01', actual: $case['startDate']);
		$this->assertSame(expected: '2026-08-15', actual: $case['endDate']);
		$this->assertSame(expected: '2026-08-20', actual: $case['plannedEndDate']);
		$this->assertSame(expected: 'Sprint 2', actual: $values['sprint']);
		$this->assertArrayNotHasKey(key: 'labels', array: $values);
	}//end testTagsDatesAndIdentifierConvergeWithTheImporter()

	/**
	 * An open issue has no end date, even with a resolution date.
	 *
	 * @return void
	 */
	public function testAnOpenIssueHasNoEndDate(): void {
		$issue = self::issue();
		$issue['fields']['resolutiondate'] = '2026-08-15T14:50:20.300+0200';

		$case = (new JiraIssueCaseMapper(site: 'https://example.atlassian.net', caseType: 'ct', userMap: []))->caseFor(issue: $issue);

		$this->assertArrayNotHasKey(key: 'endDate', array: $case);
		$this->assertArrayNotHasKey(key: 'startDate', array: $case);
	}//end testAnOpenIssueHasNoEndDate()

	/**
	 * A comment becomes a note equal to the importer's comment job.
	 *
	 * @return void
	 */
	public function testACommentBecomesANote(): void {
		$comment = [
			'id'      => 777,
			'author'  => ['accountId' => 'acc-1', 'displayName' => 'Jan de Vries'],
			'created' => '2026-09-01T10:00:00.000+0200',
			'body'    => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Opgelost in 1.2']]]]],
		];

		$this->assertSame(
			expected: [
				'objectUuid'    => '84365a04-4215-5789-8cb5-1d7f340b9015',
				'objectType'    => 'openregister',
				'author'        => 'jan-de-vries',
				'created'       => '2026-09-01T10:00:00.000+02:00',
				'message'       => 'Opgelost in 1.2',
				'truncated'     => false,
				'fullLength'    => 15,
				'jiraCommentId' => '777',
			],
			actual: (new JiraIssueCaseMapper(userMap: []))->noteFor(comment: $comment, caseUuid: '84365a04-4215-5789-8cb5-1d7f340b9015')
		);
	}//end testACommentBecomesANote()

	/**
	 * A long comment is cut to 1,000 characters, marker included, and kept whole.
	 *
	 * @return void
	 */
	public function testALongCommentIsCutAndKept(): void {
		$note = (new JiraIssueCaseMapper(userMap: []))->noteFor(comment: ['body' => str_repeat('a', 1200)], caseUuid: 'x');

		$this->assertSame(expected: 1000, actual: mb_strlen($note['message']));
		$this->assertStringEndsWith(suffix: 'aa [...]', string: $note['message']);
		$this->assertTrue(condition: $note['truncated']);
		$this->assertSame(expected: 1200, actual: $note['fullLength']);
		$this->assertSame(expected: str_repeat('a', 1200), actual: $note['fullMessage']);
		$this->assertNull(actual: $note['author']);
	}//end testALongCommentIsCutAndKept()

	/**
	 * Atlassian Document Format flattens as the importer flattens it.
	 *
	 * @return void
	 */
	public function testAdfFlattensAsTheImporterDoes(): void {
		$paragraph = static fn (string $text): array => ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]];
		$document  = [
			'type'    => 'doc',
			'content' => [
				['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hallo '], ['type' => 'mention', 'attrs' => ['text' => '@Jan']]]],
				['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [$paragraph('een')]]]],
				[
					'type'    => 'table',
					'content' => [
						[
							'type'    => 'tableRow',
							'content' => [['type' => 'tableHeader', 'content' => [$paragraph('a')]], ['type' => 'tableCell', 'content' => [$paragraph('b')]]],
						],
					],
				],
				['type' => 'mediaSingle', 'content' => [['type' => 'media', 'attrs' => ['id' => 'm1']]]],
				['type' => 'codeBlock', 'content' => [['type' => 'text', 'text' => "x=1\n"]]],
			],
		];

		$this->assertSame(expected: "Hallo @Jan\n- een\na | b\n[attachment: m1]```\nx=1\n```", actual: (new AdfText())->plain(node: $document));
	}//end testAdfFlattensAsTheImporterDoes()
}//end class
