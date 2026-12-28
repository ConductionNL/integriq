<?php

/**
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Parity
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

namespace OCA\Integriq\Tests\Unit\Parity;

use OCA\Integriq\Service\Synchronization\FieldMerge;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * FieldMerge with the issue as source and the case as target decides what the retired
 * FieldReconciler decided, on its fixtures and more. Its decisions are frozen in
 * tests/fixtures/parity/field-merge-decisions.json, so the old class can be deleted.
 */
final class FieldMergeParityTest extends TestCase {

	/**
	 * 10:00 on a day in 2026, as a timestamp.
	 */
	private const TEN = 1797760800;

	/**
	 * Synced hashes, case values, issue values and times.
	 *
	 * @return array<string, array{0: array, 1: array, 2: array, 3: array{case: int, issue: int}}>
	 */
	public static function pairs(): array {
		$hash  = static fn (mixed $value): string => FieldMerge::hash(value: $value);
		$times = ['case' => self::TEN, 'issue' => (self::TEN + 300)];

		return [
			'both edit the title'      => [['title' => $hash('Old title')], ['title' => 'Case title'], ['title' => 'Issue title'], $times],
			'the later case edit wins' => [['title' => $hash('Old')], ['title' => 'Case title'], ['title' => 'Issue title'], ['case' => (self::TEN + 600), 'issue' => (self::TEN + 300)]],
			'a tie goes to the issue'  => [['title' => $hash('Old')], ['title' => 'C'], ['title' => 'I'], ['case' => self::TEN, 'issue' => self::TEN]],
			'one side and equal pairs' => [
				['title' => $hash('T'), 'body' => $hash('B'), 'state' => $hash('open'), 'labels' => $hash([])],
				['title' => 'New T', 'body' => 'B', 'state' => 'open', 'labels' => ['bug']],
				['title' => 'T', 'body' => 'New B', 'state' => 'open', 'labels' => ['bug']],
				$times,
			],
			'never synced'             => [[], [], ['milestone' => 'v1'], $times],
			'a field only on the case' => [['assignee' => $hash('jan')], ['assignee' => null], [], $times],
			'unicode and lists'        => [['labels' => $hash(['één'])], ['labels' => ['één', 'twee']], ['labels' => ['één']], $times],
		];
	}//end pairs()

	/**
	 * Every field decides what the old reconciler decided, as frozen in the fixture.
	 *
	 * @param array                        $synced The synced hashes.
	 * @param array                        $case   The case values.
	 * @param array                        $issue  The issue values.
	 * @param array{case: int, issue: int} $times  The change times.
	 *
	 * @return void
	 */
	#[DataProvider('pairs')]
	public function testFieldMergeEqualsTheFrozenDecisions(array $synced, array $case, array $issue, array $times): void {
		$name     = (string)$this->dataName();
		$frozen   = json_decode((string)file_get_contents(__DIR__ . '/../../fixtures/parity/field-merge-decisions.json'), true, 512, JSON_THROW_ON_ERROR);
		$expected = $frozen[$name];
		$new      = (new FieldMerge())->merge(synced: $synced, values: ['source' => $issue, 'target' => $case], times: ['source' => $times['issue'], 'target' => $times['case']]);

		$this->assertSame(expected: array_keys($expected), actual: array_keys($new));
		foreach ($expected as $field => $decision) {
			$this->assertSame(expected: $decision['action'], actual: $new[$field]['action'], message: (string)$field);
			$this->assertSame(expected: $decision['value'], actual: $new[$field]['value'], message: (string)$field);
			$this->assertSame(expected: $decision['conflict'] === null, actual: $new[$field]['conflict'] === null, message: (string)$field);
			if ($decision['conflict'] !== null) {
				$this->assertSame(expected: $decision['conflict']['lost'], actual: $new[$field]['conflict']['lost']);
				$this->assertSame(expected: $decision['conflict']['target'], actual: $new[$field]['conflict']['target']);
				$this->assertSame(expected: $decision['conflict']['source'], actual: $new[$field]['conflict']['source']);
			}
		}
	}//end testFieldMergeEqualsTheFrozenDecisions()

	/**
	 * Every data set has its frozen decisions, and no frozen set is orphaned.
	 *
	 * @return void
	 */
	public function testTheFixtureCoversEveryPair(): void {
		$frozen = json_decode((string)file_get_contents(__DIR__ . '/../../fixtures/parity/field-merge-decisions.json'), true, 512, JSON_THROW_ON_ERROR);

		$this->assertSame(expected: array_keys(self::pairs()), actual: array_keys($frozen));
	}//end testTheFixtureCoversEveryPair()
}//end class
