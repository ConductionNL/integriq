<?php

/**
 * Case-type routing of the mapped case, pinned against the importer's own split output.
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

use OCA\Integriq\Service\JiraTempoSync\CaseIndex;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseRelations;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseResult;
use OCA\Integriq\Service\JiraTempoSync\JiraCaseSplit;
use OCA\Integriq\Service\JiraTempoSync\JiraIssueCaseMapper;
use OCA\Integriq\Service\JiraTempoSync\JiraIssueCases;
use PHPUnit\Framework\TestCase;

/**
 * Every expected value in fixtures/case-type-split.json was produced by running
 * jira-migration#10 importer/pipelines/cases.py issue_to_case() and case_result()
 * with JIRA_MIG_CASE_TYPES=split on synthetic issues.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-an-issue-lands-on-the-case-type-of-its-jira-issue-type-req-jts-019
 */
class JiraCaseSplitTest extends TestCase {

	/**
	 * Properties the sync writes that the importer leaves out (both declared by the Issue type).
	 */
	private const SYNC_ONLY = ['issueUrl', 'trackerStatus'];

	/**
	 * Case type, status and properties match the importer's split cases.
	 *
	 * @return void
	 */
	public function testCasesLandOnTheImportersCaseType(): void {
		foreach (self::fixture() as $expected) {
			$issue = $expected['issue'];
			$case  = (new JiraIssueCaseMapper())->caseFor(issue: $issue, site: '', caseType: 'issue-type', userMap: []);
			$case  = (new JiraCaseSplit())->route(case: $case, issue: $issue);
			$key   = (string) $issue['key'];

			self::assertSame(expected: $expected['caseType'], actual: $case['caseType'], message: $key);
			self::assertSame(expected: $expected['status'], actual: $case['status'], message: $key);

			$actual = [];
			foreach ($case['properties'] as $entry) {
				if (in_array($entry['name'], self::SYNC_ONLY, true) === false) {
					$actual[$entry['name']] = $entry;
				}
			}

			$want = array_column($expected['properties'], null, 'name');
			ksort($actual);
			ksort($want);
			self::assertSame(expected: $want, actual: $actual, message: $key);
		}
	}//end testCasesLandOnTheImportersCaseType()

	/**
	 * A closed issue's result takes the routed type's result names and ids.
	 *
	 * @return void
	 */
	public function testResultsTakeTheRoutedResultTypes(): void {
		foreach (self::fixture() as $expected) {
			$issue  = $expected['issue'];
			$result = (new JiraCaseResult())->resultFor(issue: $issue, caseId: 'case-id');
			if ($expected['result'] === null) {
				self::assertNull(actual: $result, message: (string) $issue['key']);
				continue;
			}

			$result = (new JiraCaseSplit())->result(result: (array) $result, issue: $issue);
			self::assertSame(expected: $expected['result']['name'], actual: $result['name'], message: (string) $issue['key']);
			self::assertSame(expected: $expected['result']['resultType'], actual: $result['resultType'], message: (string) $issue['key']);
		}
	}//end testResultsTakeTheRoutedResultTypes()

	/**
	 * The shared mapping routes the case and its result only with caseTypes = split.
	 *
	 * @return void
	 */
	public function testTheSharedMappingRoutesOnlyWhenSplit(): void {
		$besluit = self::fixture()[4];
		$cases   = new JiraIssueCases(relations: new JiraCaseRelations(index: $this->createMock(CaseIndex::class)));

		$plain = $cases->cases(reader: new ScriptedSourceReader(answers: []), issues: [$besluit['issue']], settings: ['caseType' => 'issue-type'])[0];
		self::assertSame(expected: 'issue-type', actual: $plain['case']['caseType']);
		self::assertSame(expected: 'Geen actie nodig', actual: $plain['result']['name']);

		$split = $cases->cases(reader: new ScriptedSourceReader(answers: []), issues: [$besluit['issue']], settings: ['caseType' => 'issue-type', 'caseTypes' => 'split'])[0];
		self::assertSame(expected: $besluit['caseType'], actual: $split['case']['caseType']);
		self::assertSame(expected: $besluit['status'], actual: $split['case']['status']);
		self::assertSame(expected: $besluit['result']['resultType'], actual: $split['result']['resultType']);
		self::assertSame(expected: $split['result']['@self']['id'], actual: $split['case']['result']);
	}//end testTheSharedMappingRoutesOnlyWhenSplit()

	/**
	 * Routing is on only with caseTypes = split.
	 *
	 * @return void
	 */
	public function testRoutingIsOnlyOnWhenSplit(): void {
		$split = new JiraCaseSplit();
		self::assertFalse(condition: $split->enabled(settings: []));
		self::assertFalse(condition: $split->enabled(settings: ['caseTypes' => 'issue']));
		self::assertTrue(condition: $split->enabled(settings: ['caseTypes' => ' Split ']));
	}//end testRoutingIsOnlyOnWhenSplit()

	/**
	 * The fixture.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function fixture(): array {
		return json_decode((string) file_get_contents(__DIR__ . '/fixtures/case-type-split.json'), true, 512, JSON_THROW_ON_ERROR);
	}//end fixture()
}//end class
