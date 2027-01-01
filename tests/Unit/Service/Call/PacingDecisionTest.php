<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Call;

use OCA\Integriq\Service\Call\PacingDecision;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * PacingDecision says how long a call waits, or that it is refused.
 */
#[CoversClass(\OCA\Integriq\Service\Call\PacingDecision::class)]
final class PacingDecisionTest extends TestCase {

	/**
	 * A default decision waits nothing and does not refuse.
	 *
	 * @return void
	 */
	public function testTheDefaultDecisionWaitsNothing(): void {
		$decision = new PacingDecision();

		$this->assertSame(0, $decision->waitMicros);
		$this->assertFalse($decision->refused);
		$this->assertSame(0, $decision->retryAfterSeconds);
		$this->assertSame(0, $decision->waitMs());
	}//end testTheDefaultDecisionWaitsNothing()

	/**
	 * The wait in milliseconds rounds up, so a call never wakes early.
	 *
	 * @return void
	 */
	public function testWaitMsRoundsUp(): void {
		$this->assertSame(1, (new PacingDecision(waitMicros: 1))->waitMs());
		$this->assertSame(1, (new PacingDecision(waitMicros: 1000))->waitMs());
		$this->assertSame(2, (new PacingDecision(waitMicros: 1001))->waitMs());
		$this->assertSame(250, (new PacingDecision(waitMicros: 250000))->waitMs());
	}//end testWaitMsRoundsUp()

	/**
	 * The refusal message names how many seconds until the next call is due.
	 *
	 * @return void
	 */
	public function testRefusalMessageNamesTheRetryDelay(): void {
		$decision = new PacingDecision(refused: true, retryAfterSeconds: 42);

		$this->assertTrue($decision->refused);
		$this->assertSame(
			'This source is paced: the next call is due in 42 seconds, longer than this call may wait.',
			$decision->refusalMessage()
		);
	}//end testRefusalMessageNamesTheRetryDelay()
}//end class
