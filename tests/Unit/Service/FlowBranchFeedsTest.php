<?php

/**
 * Unit tests for FlowBranchFeeds.
 *
 * A branch reads the result of the last service step before it; branch and
 * approval steps pass that result through. These pin the feed per path into
 * a branch, and that disagreeing paths give no single feed.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/flow-orchestration/spec.md#requirement-the-migration-must-translate-branch-conditions-onto-the-engines-item
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\FlowBranchFeeds;
use OCA\Integriq\Service\FlowTokenConditionTranslator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Service\FlowBranchFeeds::class)]
class FlowBranchFeedsTest extends TestCase {

	/**
	 * A branch directly after a service step is fed by that step.
	 *
	 * @return void
	 */
	public function testTheStepBeforeABranchFeedsIt(): void {
		$feeds = new FlowBranchFeeds(steps: [
			['order' => 10, 'type' => 'call'],
			['order' => 20, 'type' => 'branch', 'branches' => []],
			['order' => 30, 'type' => 'mapping'],
		]);

		$this->assertSame(expected: 'call', actual: $feeds->feedOf(order: 20));
		$this->assertSame(expected: 'call', actual: $feeds->feedOf(order: 30), message: 'A step after a branch is fed by what reached the branch');

	}//end testTheStepBeforeABranchFeedsIt()

	/**
	 * A first branch is fed by the flow's input.
	 *
	 * @return void
	 */
	public function testAFirstBranchIsFedByTheInput(): void {
		$feeds = new FlowBranchFeeds(steps: [
			['order' => 1, 'type' => 'branch', 'branches' => []],
			['order' => 2, 'type' => 'mapping'],
		]);

		$this->assertSame(expected: FlowTokenConditionTranslator::FEED_INPUT, actual: $feeds->feedOf(order: 1));

	}//end testAFirstBranchIsFedByTheInput()

	/**
	 * Approval and branch steps pass the result through to a later branch.
	 *
	 * @return void
	 */
	public function testApprovalsAndBranchesPassTheResultThrough(): void {
		$feeds = new FlowBranchFeeds(steps: [
			['order' => 1, 'type' => 'mapping'],
			['order' => 2, 'type' => 'approval'],
			['order' => 3, 'type' => 'branch', 'branches' => [['condition' => ['var' => 'a'], 'nextStepOrder' => 5]]],
			['order' => 4, 'type' => 'event'],
			['order' => 5, 'type' => 'branch', 'branches' => []],
		]);

		$this->assertSame(expected: 'mapping', actual: $feeds->feedOf(order: 3));
		$this->assertNull(
			actual: $feeds->feedOf(order: 5),
			message: 'Step 5 is reached from the event step and, through branch 3, from the mapping: no single feed'
		);

	}//end testApprovalsAndBranchesPassTheResultThrough()

	/**
	 * A branch reached only through another branch takes that branch's feed,
	 * and a branch's default target is fed through it as well.
	 *
	 * @return void
	 */
	public function testABranchTargetIsFedThroughTheBranch(): void {
		$feeds = new FlowBranchFeeds(steps: [
			['order' => 1, 'type' => 'call'],
			['order' => 2, 'type' => 'branch', 'branches' => [['condition' => ['var' => 'a'], 'nextStepOrder' => 4]], 'defaultNextStepOrder' => 5],
			['order' => 3, 'type' => 'mapping'],
			['order' => 4, 'type' => 'branch', 'branches' => [], 'defaultNextStepOrder' => 1],
			['order' => 5, 'type' => 'branch', 'branches' => []],
		]);

		$this->assertNull(actual: $feeds->feedOf(order: 4), message: 'Step 4 follows mapping 3 and is branch 2\'s target after call 1: no single feed');
		$this->assertSame(expected: 'call', actual: $feeds->feedOf(order: 5), message: 'Step 5 is reached only by branch 2\'s default, after call 1');

	}//end testABranchTargetIsFedThroughTheBranch()

	/**
	 * A loop of branches ends instead of recursing forever, and an unknown
	 * order has no feed.
	 *
	 * @return void
	 */
	public function testALoopEndsAndAnUnknownOrderHasNoFeed(): void {
		$feeds = new FlowBranchFeeds(steps: [
			['order' => 1, 'type' => 'mapping'],
			['order' => 2, 'type' => 'branch', 'branches' => [['condition' => ['var' => 'a'], 'nextStepOrder' => 3]], 'defaultNextStepOrder' => 3],
			['order' => 3, 'type' => 'branch', 'branches' => [['condition' => ['var' => 'b'], 'nextStepOrder' => 2]], 'defaultNextStepOrder' => 1],
		]);

		$this->assertSame(expected: 'mapping', actual: $feeds->feedOf(order: 2));
		$this->assertSame(expected: 'mapping', actual: $feeds->feedOf(order: 3));
		$this->assertNull(actual: $feeds->feedOf(order: 99));

	}//end testALoopEndsAndAnUnknownOrderHasNoFeed()

	/**
	 * A step with a run-if condition may be skipped, leaving the earlier result
	 * in place: a step after it has no single feed when the two differ.
	 *
	 * @return void
	 */
	public function testAConditionedStepLeavesTheFeedAmbiguous(): void {
		$feeds = new FlowBranchFeeds(steps: [
			['order' => 10, 'type' => 'call'],
			['order' => 20, 'type' => 'mapping', 'condition' => ['var' => 'x']],
			['order' => 30, 'type' => 'branch', 'branches' => []],
		]);

		$this->assertNull($feeds->feedOf(order: 30));

		$unconditioned = new FlowBranchFeeds(steps: [
			['order' => 10, 'type' => 'call'],
			['order' => 20, 'type' => 'mapping'],
			['order' => 30, 'type' => 'branch', 'branches' => []],
		]);
		$this->assertSame(expected: 'mapping', actual: $unconditioned->feedOf(order: 30));

	}//end testAConditionedStepLeavesTheFeedAmbiguous()
}//end class
