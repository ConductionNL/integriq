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
		$case = JiraIssueCaseMapper::caseFor(
			issue: self::issue(),
			site: 'https://example.atlassian.net/',
			caseType: 'case-type-1',
			userMap: [],
			definitions: ['externeSleutel' => 'def-key']
		);

		$this->assertSame(expected: ['id' => '84365a04-4215-5789-8cb5-1d7f340b9015'], actual: $case['@self']);
		$this->assertSame(expected: 'Zoeken geeft geen resultaten', actual: $case['title']);
		$this->assertSame(expected: 'Stappen', actual: $case['description']);
		$this->assertSame(expected: 'case-type-1', actual: $case['caseType']);
		$this->assertSame(
			expected: [
				['propertyDefinition' => 'def-key', 'name' => 'externeSleutel', 'value' => 'WOO-589'],
				['name' => 'type', 'value' => 'bug'],
				['name' => 'prioriteit', 'value' => 'kritiek'],
				['name' => 'component', 'value' => 'opencatalogi, search'],
				['name' => 'melder', 'value' => 'ex-557058ab'],
				['name' => 'behandelaar', 'value' => 'jan-de-vries'],
				['name' => 'issueUrl', 'value' => 'https://example.atlassian.net/browse/WOO-589'],
				['name' => 'trackerStatus', 'value' => 'in behandeling'],
				['name' => 'labels', 'value' => '["klant","woo"]'],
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
		$case    = JiraIssueCaseMapper::caseFor(issue: $issue, site: 'https://example.atlassian.net', caseType: 'ct', userMap: $userMap);
		$values = array_column($case['properties'], 'value', 'name');

		$this->assertSame(expected: 'WOO-589', actual: $case['title']);
		$this->assertSame(expected: 'taak', actual: $values['type']);
		$this->assertSame(expected: 'normaal', actual: $values['prioriteit']);
		$this->assertSame(expected: 'jdoe', actual: $values['melder']);
		$this->assertArrayNotHasKey(key: 'behandelaar', array: $values);
	}//end testMappedUsersAndDefaults()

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

		$this->assertSame(expected: "Hallo @Jan\n- een\na | b\n[media:m1]```\nx=1\n```", actual: AdfText::plain(node: $document));
	}//end testAdfFlattensAsTheImporterDoes()
}//end class
