<?php

/**
 * Tests for the per-field reconciliation of the issue-tracker sync (REQ-ITS-006).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\IssueTrackerSync;

use OCA\Integriq\Service\IssueTrackerSync\FieldReconciler;
use PHPUnit\Framework\TestCase;

/**
 * Per-field reconciliation: one side copied, the later write wins, the loser kept.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
 */
final class FieldReconcilerTest extends TestCase {
	/**
	 * 10:00 and 10:05 on one day, as Unix seconds.
	 */
	private const TEN = 1797760800;

	/**
	 * Both sides as the reconciler reads them.
	 *
	 * @param array<string, mixed> $case  The case's values.
	 * @param array<string, mixed> $issue The issue's values.
	 *
	 * @return array{case: array{values: array<string, mixed>, at: int}, issue: array{values: array<string, mixed>, at: int}}
	 */
	private static function sides(array $case, array $issue): array {
		return ['case' => ['values' => $case, 'at' => self::TEN], 'issue' => ['values' => $issue, 'at' => (self::TEN + 300)]];
	}//end sides()

	/**
	 * Scenario "Both sides edit the title": the issue's later title wins and the case's title is kept.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/issue-tracker-sync/spec.md#scenario-both-sides-edit-the-title
	 */
	public function testBothSidesEditTheTitle(): void {
		$synced = ['title' => FieldReconciler::hash(value: 'Old title')];

		$decision = (new FieldReconciler())->reconcile(synced: $synced, sides: self::sides(case: ['title' => 'Case title'], issue: ['title' => 'Issue title']))['title'];

		$this->assertSame(expected: FieldReconciler::TO_CASE, actual: $decision['action']);
		$this->assertSame(expected: 'Issue title', actual: $decision['value']);
		$this->assertSame(expected: 'issue-sync.conflict', actual: $decision['conflict']['type']);
		$this->assertSame(expected: ['value' => 'Case title', 'at' => self::TEN], actual: $decision['conflict']['case']);
		$this->assertSame(expected: 'case', actual: $decision['conflict']['lost']);
	}//end testBothSidesEditTheTitle()

	/**
	 * When the case changed later, the case wins and the issue's value is the one kept.
	 *
	 * @return void
	 */
	public function testTheLaterCaseEditWins(): void {
		$sides = self::sides(case: ['title' => 'Case title'], issue: ['title' => 'Issue title']);
		$sides['case']['at'] = (self::TEN + 600);

		$decision = (new FieldReconciler())->reconcile(synced: ['title' => FieldReconciler::hash(value: 'Old')], sides: $sides)['title'];

		$this->assertSame(expected: FieldReconciler::TO_ISSUE, actual: $decision['action']);
		$this->assertSame(expected: 'Case title', actual: $decision['value']);
		$this->assertSame(expected: 'issue', actual: $decision['conflict']['lost']);
	}//end testTheLaterCaseEditWins()

	/**
	 * One changed side is copied, an unchanged pair and a pair changed to the same value do nothing.
	 *
	 * @return void
	 */
	public function testOneSideIsCopiedAndEqualPairsDoNothing(): void {
		$synced = ['title' => FieldReconciler::hash(value: 'T'), 'body' => FieldReconciler::hash(value: 'B'), 'state' => FieldReconciler::hash(value: 'open'), 'labels' => FieldReconciler::hash(value: [])];
		$case   = ['title' => 'New T', 'body' => 'B', 'state' => 'open', 'labels' => ['bug']];
		$issue  = ['title' => 'T', 'body' => 'New B', 'state' => 'open', 'labels' => ['bug']];

		$decisions = (new FieldReconciler())->reconcile(synced: $synced, sides: self::sides(case: $case, issue: $issue));

		$this->assertSame(expected: ['action' => FieldReconciler::TO_ISSUE, 'value' => 'New T', 'conflict' => null], actual: $decisions['title']);
		$this->assertSame(expected: ['action' => FieldReconciler::TO_CASE, 'value' => 'New B', 'conflict' => null], actual: $decisions['body']);
		$this->assertSame(expected: FieldReconciler::NONE, actual: $decisions['state']['action']);
		$this->assertSame(expected: FieldReconciler::NONE, actual: $decisions['labels']['action']);
	}//end testOneSideIsCopiedAndEqualPairsDoNothing()

	/**
	 * A field never synced before, carried by one side only, is copied to the other.
	 *
	 * @return void
	 */
	public function testAFieldNeverSyncedIsCopied(): void {
		$decisions = (new FieldReconciler())->reconcile(synced: [], sides: self::sides(case: [], issue: ['milestone' => 'v1']));

		$this->assertSame(expected: ['action' => FieldReconciler::TO_CASE, 'value' => 'v1', 'conflict' => null], actual: $decisions['milestone']);
	}//end testAFieldNeverSyncedIsCopied()
}//end class
