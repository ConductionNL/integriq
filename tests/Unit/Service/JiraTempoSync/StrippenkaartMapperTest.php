<?php

/**
 * The strippenkaart mapping gives the pools and drawdowns the Python importer gives.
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


use OCA\Integriq\Service\JiraTempoSync\StrippenkaartCards;
use OCA\Integriq\Service\JiraTempoSync\StrippenkaartMapper;
use PHPUnit\Framework\TestCase;

/**
 * Compares against `fixtures/strippenkaart-expected.json`, which
 * `fixtures/strippenkaart-expected.py` builds by running jira-migration's
 * `importer/pipelines/strippenkaart.py` on the same synthetic fixture.
 *
 * @covers \OCA\Integriq\Service\JiraTempoSync\StrippenkaartMapper
 * @covers \OCA\Integriq\Service\JiraTempoSync\StrippenkaartCards
 * @uses   \OCA\Integriq\Service\JiraTempoSync\JiraIds
 */
class StrippenkaartMapperTest extends TestCase {
	/**
	 * The importer's pools, by id, are the mapper's pools.
	 *
	 * @return void
	 */
	public function testPoolsMatchTheImporter(): void {
		[$built, $expected] = $this->built();

		self::assertSame(expected: array_column($expected['pools'], 'poolId'), actual: array_column($built['pools'], 'poolId'));
		foreach ($expected['pools'] as $index => $pool) {
			self::assertEquals(expected: self::sorted(row: $pool), actual: self::sorted(row: $built['pools'][$index]), message: $pool['poolId']);
		}
	}//end testPoolsMatchTheImporter()

	/**
	 * The importer's drawdowns, in order and by id, are the mapper's drawdowns.
	 *
	 * @return void
	 */
	public function testDrawdownsMatchTheImporter(): void {
		[$built, $expected] = $this->built();

		self::assertCount(expectedCount: count($expected['drawdowns']), haystack: $built['drawdowns']);
		foreach ($expected['drawdowns'] as $index => $drawdown) {
			$actual = self::sorted(row: $built['drawdowns'][$index]);
			self::assertEquals(expected: self::sorted(row: $drawdown), actual: $actual, message: $drawdown['drawdownId']);
		}
	}//end testDrawdownsMatchTheImporter()

	/**
	 * The counts are the importer's counts.
	 *
	 * @return void
	 */
	public function testCountsMatchTheImporter(): void {
		[$built, $expected] = $this->built();

		self::assertEquals(expected: self::sorted(row: $expected['counts']), actual: self::sorted(row: $built['counts']));
	}//end testCountsMatchTheImporter()

	/**
	 * Building twice gives the same objects (no state carried between builds).
	 *
	 * @return void
	 */
	public function testBuildIsRepeatable(): void {
		$fixture = self::fixture();
		$mapper  = new StrippenkaartMapper(cards: new StrippenkaartCards(accounts: $fixture['accounts']));
		$read    = array_intersect_key($fixture, ['budgetIssues' => true, 'cardIssues' => true, 'worklogs' => true]);

		self::assertSame(expected: $mapper->build(read: $read), actual: $mapper->build(read: $read));
	}//end testBuildIsRepeatable()

	/**
	 * The attribute wins over the issue's account; an attribute on another account draws nothing.
	 *
	 * @return void
	 */
	public function testWorklogAttributeWinsOverTheIssueAccount(): void {
		$cards  = new StrippenkaartCards(accounts: self::fixture()['accounts']);
		$issues = ['100' => 'CARD-OPEN'];

		self::assertSame(expected: 'CARD-OPEN', actual: $cards->worklogCard(worklog: ['issue' => ['id' => 100]], issueCards: $issues));
		$elsewhere = ['issue' => ['id' => 100], 'attributes' => ['values' => [['key' => '_Acount_', 'value' => 'DEV-1']]]];
		self::assertNull(actual: $cards->worklogCard(worklog: $elsewhere, issueCards: $issues));
		self::assertSame(expected: ['11', '12', '13', '14'], actual: $cards->accountIds());
		self::assertNull(actual: $cards->attribute(worklog: ['attributes' => ['values' => [['key' => '_Acount_', 'value' => '']]]]));
	}//end testWorklogAttributeWinsOverTheIssueAccount()

	/**
	 * Accounts given bare (not under `results`) are read too; other rows are ignored.
	 *
	 * @return void
	 */
	public function testBareAccountList(): void {
		$rows  = [['id' => 1, 'key' => 'K', 'category' => ['name' => 'Strippenkaart']], 'noise', ['key' => 'X', 'category' => 'Strippenkaart']];
		$cards = new StrippenkaartCards(accounts: $rows);

		self::assertSame(expected: ['K'], actual: array_keys($cards->cards()));
		self::assertNull(actual: $cards->issueCard(issue: ['fields' => ['customfield_10028' => 'not-an-object']]));
	}//end testBareAccountList()

	/**
	 * Build the fixture and read the importer's output.
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>} Built and expected.
	 */
	private function built(): array {
		$fixture  = self::fixture();
		$mapper   = new StrippenkaartMapper(cards: new StrippenkaartCards(accounts: $fixture['accounts']));
		$built    = $mapper->build(read: array_intersect_key($fixture, ['budgetIssues' => true, 'cardIssues' => true, 'worklogs' => true]));
		$expected = json_decode((string)file_get_contents(__DIR__ . '/fixtures/strippenkaart-expected.json'), true);

		return [$built, $expected];
	}//end built()

	/**
	 * The synthetic fixture.
	 *
	 * @return array<string, mixed> The fixture.
	 */
	private static function fixture(): array {
		return json_decode((string)file_get_contents(__DIR__ . '/fixtures/strippenkaart.json'), true);
	}//end fixture()

	/**
	 * A row with its keys sorted, nested too.
	 *
	 * @param array<string, mixed> $row The row.
	 *
	 * @return array<string, mixed> Sorted.
	 */
	private static function sorted(array $row): array {
		ksort($row);

		foreach ($row as $key => $value) {
			if (is_array($value) === true && array_is_list($value) === false) {
				$row[$key] = self::sorted(row: $value);
			}
		}

		return $row;
	}//end sorted()
}//end class
