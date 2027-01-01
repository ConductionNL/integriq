<?php

/**
 * Tests for the request budget of the issue-tracker sync (REQ-ITS-002).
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

use OCA\Integriq\Service\IssueTrackerSync\RequestBudget;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The budget pauses a run below its floor of remaining requests, until the reset the response names.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
 */
#[CoversClass(RequestBudget::class)]
final class RequestBudgetTest extends TestCase {
	/**
	 * Below the floor the budget pauses until the reset and says why, with the reset as UTC time.
	 *
	 * @return void
	 */
	public function testBelowTheFloorThePauseEndsAtTheReset(): void {
		$budget = new RequestBudget(floor: 10);
		$why    = $budget->observe(headers: ['X-RateLimit-Remaining' => '9', 'X-RateLimit-Reset' => '1767225600']);

		$this->assertSame(
			expected: 'GitHub requests remaining (9) below the floor (10); pausing until 2026-01-01T00:00:00Z.',
			actual: $why
		);
		$this->assertSame(expected: 1767225600, actual: $budget->pausedUntil());
		$this->assertFalse(condition: $budget->mayCall(now: 1767225599));
		$this->assertTrue(condition: $budget->mayCall(now: 1767225600));
		$this->assertTrue(condition: $budget->mayCall(now: 1767225601));
	}//end testBelowTheFloorThePauseEndsAtTheReset()

	/**
	 * Exactly at the floor the run goes on and no pause is recorded.
	 *
	 * @return void
	 */
	public function testAtTheFloorTheRunGoesOn(): void {
		$budget = new RequestBudget(floor: 10);

		$this->assertNull(actual: $budget->observe(headers: ['X-RateLimit-Remaining' => '10', 'X-RateLimit-Reset' => '5000']));
		$this->assertSame(expected: 0, actual: $budget->pausedUntil());
		$this->assertTrue(condition: $budget->mayCall(now: 0));
	}//end testAtTheFloorTheRunGoesOn()

	/**
	 * The default floor is 500 requests.
	 *
	 * @return void
	 */
	public function testTheDefaultFloorIsFiveHundred(): void {
		$this->assertSame(expected: 500, actual: RequestBudget::DEFAULT_FLOOR);
		$this->assertNull(actual: (new RequestBudget())->observe(headers: ['x-ratelimit-remaining' => '500', 'x-ratelimit-reset' => '1']));
		$this->assertNotNull(actual: (new RequestBudget())->observe(headers: ['x-ratelimit-remaining' => '499', 'x-ratelimit-reset' => '1']));
	}//end testTheDefaultFloorIsFiveHundred()

	/**
	 * A response that misses either header, or carries a value that is not a number, does not pause.
	 *
	 * @return void
	 */
	public function testAnIncompleteOrUnreadableAnswerDoesNotPause(): void {
		$budget = new RequestBudget(floor: 10);

		$this->assertNull(actual: $budget->observe(headers: ['X-RateLimit-Remaining' => '0']));
		$this->assertNull(actual: $budget->observe(headers: ['X-RateLimit-Reset' => '5000']));
		$this->assertNull(actual: $budget->observe(headers: ['X-RateLimit-Remaining' => 'none', 'X-RateLimit-Reset' => '5000']));
		$this->assertNull(actual: $budget->observe(headers: ['X-RateLimit-Remaining' => '0', 'X-RateLimit-Reset' => 'soon']));
		$this->assertNull(actual: $budget->observe(headers: ['X-RateLimit-Remaining' => [], 'X-RateLimit-Reset' => ['5000']]));
		$this->assertSame(expected: 0, actual: $budget->pausedUntil());
	}//end testAnIncompleteOrUnreadableAnswerDoesNotPause()

	/**
	 * A header given as a list is read by its first value, whatever the case of its name.
	 *
	 * @return void
	 */
	public function testAListHeaderIsReadByItsFirstValue(): void {
		$budget = new RequestBudget(floor: 10);
		$why    = $budget->observe(headers: ['x-RATELIMIT-remaining' => ['3', '900'], 'X-Ratelimit-Reset' => ['7000', '8000']]);

		$this->assertNotNull(actual: $why);
		$this->assertStringContainsString(needle: 'remaining (3)', haystack: $why);
		$this->assertSame(expected: 7000, actual: $budget->pausedUntil());
	}//end testAListHeaderIsReadByItsFirstValue()

	/**
	 * A later answer below the floor moves the pause to its own reset.
	 *
	 * @return void
	 */
	public function testALaterLowAnswerMovesThePause(): void {
		$budget = new RequestBudget(floor: 10);
		$budget->observe(headers: ['X-RateLimit-Remaining' => '1', 'X-RateLimit-Reset' => '7000']);
		$budget->observe(headers: ['X-RateLimit-Remaining' => '20', 'X-RateLimit-Reset' => '9000']);
		$this->assertSame(expected: 7000, actual: $budget->pausedUntil());

		$budget->observe(headers: ['X-RateLimit-Remaining' => '2', 'X-RateLimit-Reset' => '9000']);
		$this->assertSame(expected: 9000, actual: $budget->pausedUntil());
	}//end testALaterLowAnswerMovesThePause()
}//end class
