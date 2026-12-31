<?php

/**
 * Unit tests for ReconciliationRun: what a reconciliation run read and claimed.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Synchronization
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Synchronization;

use OCA\Integriq\Service\Synchronization\ReconciliationRun;
use OCA\Integriq\Service\SynchronizationRunLog;
use PHPUnit\Framework\TestCase;

/**
 * Listed means present in the target and non-empty; unclaimed means listed and not claimed.
 *
 * @spec openspec/specs/staff-timetable-sync/spec.md#requirement-a-nightly-run-repairs-drift-without-making-teachers-inactive-on-a-partial-read-req-hrs-004
 */
final class ReconciliationRunTest extends TestCase {

	/**
	 * Build a run over the given target items.
	 *
	 * @param array<string, array> $items The target items by id.
	 *
	 * @return ReconciliationRun The run.
	 */
	private function makeRun(array $items): ReconciliationRun {
		$run = new ReconciliationRun(synchronization: ['id' => 's1'], log: $this->createStub(type: SynchronizationRunLog::class));
		$run->targetItems = $items;

		return $run;
	}//end makeRun()

	/**
	 * Only a non-empty id that the target lists counts as listed.
	 *
	 * @return void
	 */
	public function testIsListedNeedsANonEmptyIdTheTargetHas(): void {
		$run = $this->makeRun(items: ['a' => [], '1' => [], '' => []]);

		$this->assertTrue(condition: $run->isListed('a'));
		$this->assertTrue(condition: $run->isListed('1'));
		$this->assertFalse(condition: $run->isListed('b'));
		$this->assertFalse(condition: $run->isListed(''));
	}//end testIsListedNeedsANonEmptyIdTheTargetHas()

	/**
	 * Claimed ids drop out of the unclaimed list; numeric ids come back as strings.
	 *
	 * @return void
	 */
	public function testUnclaimedLeavesOutClaimedIds(): void {
		$run = $this->makeRun(items: ['a' => [], 'b' => [], '7' => []]);
		$run->claimed = ['b' => true];

		$this->assertSame(expected: ['a', '7'], actual: $run->unclaimed());
	}//end testUnclaimedLeavesOutClaimedIds()

	/**
	 * A new run has an incomplete empty report.
	 *
	 * @return void
	 */
	public function testNewRunStartsWithAnIncompleteEmptyReport(): void {
		$run = $this->makeRun(items: []);

		$this->assertFalse(condition: $run->report['complete']);
		$this->assertSame(expected: [], actual: $run->report['created']);
		$this->assertSame(expected: [], actual: $run->unclaimed());
	}//end testNewRunStartsWithAnIncompleteEmptyReport()
}//end class
