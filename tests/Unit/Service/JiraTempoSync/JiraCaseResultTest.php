<?php

/**
 * Tests for JiraCaseResult and JiraIssueCases.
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
use OCA\Integriq\Service\JiraTempoSync\JiraCaseResult;
use OCA\Integriq\Service\JiraTempoSync\JiraIssueCases;
use PHPUnit\Framework\TestCase;

/**
 * A closed issue's result converges with the importer's `case_result`.
 */
class JiraCaseResultTest extends TestCase {

	/**
	 * Open, done, won't fix (ADF reason), rejected and closed without resolution, against
	 * the importer's own output (`fixtures/jira-case-results.json`, generated with `case_result`).
	 *
	 * @return void
	 */
	public function testTheResultIsTheImporters(): void {
		$fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/jira-case-results.json'), true);

		foreach ($fixture as $row) {
			self::assertSame(
				expected: $row['result'],
				actual: (new JiraCaseResult())->resultFor(issue: $row['issue'], caseId: $row['case']),
				message: (string) $row['issue']['id']
			);
		}
	}//end testTheResultIsTheImporters()

	/**
	 * The mapping hands the result over with the case, which names it; an open issue has none.
	 *
	 * @return void
	 */
	public function testTheCaseNamesItsResult(): void {
		$fixture = json_decode((string) file_get_contents(__DIR__ . '/fixtures/jira-case-results.json'), true);
		$index   = $this->createMock(originalClassName: CaseIndex::class);
		$reader  = new ScriptedSourceReader(answers: []);
		$issues  = [$fixture[0]['issue'], $fixture[1]['issue']];

		$pairs = (new JiraIssueCases(relations: new JiraCaseRelations(index: $index)))->cases(
			read: ['reader' => $reader, 'issues' => $issues],
			settings: ['site' => 'https://example.atlassian.net', 'caseType' => 'ct', 'userMap' => []]
		);

		self::assertNull(actual: $pairs[0]['result']);
		self::assertArrayNotHasKey(key: 'result', array: $pairs[0]['case']);
		self::assertSame(expected: $fixture[1]['result'], actual: $pairs[1]['result']);
		self::assertSame(expected: $fixture[1]['result']['@self']['id'], actual: $pairs[1]['case']['result']);
		self::assertSame(expected: $fixture[1]['case'], actual: $pairs[1]['case']['@self']['id']);
	}//end testTheCaseNamesItsResult()
}//end class
