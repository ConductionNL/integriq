<?php

/**
 * Unit tests: the real pacer clock reads the time and waits.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/changes/archive/2026-11-25-sources-outbound-rate-limit-pacing/specs/http-call-engine/spec.md#requirement-calls-to-a-source-are-spaced-to-stay-under-its-limit-req-rlpc-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Call;

use OCA\Integriq\Service\Call\PacerClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The clock reports microseconds since the epoch and sleeps only for a positive wait.
 */
#[CoversClass(\OCA\Integriq\Service\Call\PacerClock::class)]
class PacerClockTest extends TestCase {

	/**
	 * nowMicros is wall-clock time in microseconds.
	 *
	 * @return void
	 */
	public function testNowMicrosIsEpochMicroseconds(): void {
		$before = (int) floor(microtime(true) * 1000000);
		$now    = (new PacerClock())->nowMicros();
		$after  = (int) ceil(microtime(true) * 1000000);

		$this->assertGreaterThanOrEqual($before - 1, $now);
		$this->assertLessThanOrEqual($after + 1, $now);
	}//end testNowMicrosIsEpochMicroseconds()

	/**
	 * A positive wait actually elapses; zero and negative waits return at once.
	 *
	 * @return void
	 */
	public function testSleepMicrosWaitsOnlyForPositiveDurations(): void {
		$clock = new PacerClock();

		$start = hrtime(true);
		$clock->sleepMicros(20000);
		$this->assertGreaterThanOrEqual(15000000, hrtime(true) - $start);

		$start = hrtime(true);
		$clock->sleepMicros(0);
		$clock->sleepMicros(-5000000);
		$this->assertLessThan(1000000000, hrtime(true) - $start);
	}//end testSleepMicrosWaitsOnlyForPositiveDurations()
}//end class
