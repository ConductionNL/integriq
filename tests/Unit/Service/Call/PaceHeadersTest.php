<?php

/**
 * PaceHeaders: the budget a response announces, under the header names the source configures.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-a-source-pauses-on-a-rate-limit-header-req-src-budget
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Call;

use OCA\Integriq\Service\Call\PaceHeaders;
use OCA\Integriq\Service\Call\PacerClock;
use OCA\Integriq\Service\Call\SourcePacer;
use OCP\ICacheFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Service\Call\PaceHeaders::class)]
#[CoversClass(\OCA\Integriq\Service\Call\SourcePacer::class)]
#[CoversClass(\OCA\Integriq\Service\CallService::class)]
class PaceHeadersTest extends TestCase {

	private const NOW = 1798000000;

	/**
	 * Without any header setting the pace does not read the budget from headers.
	 *
	 * @return void
	 */
	public function testOnlyAConfiguredPaceReadsHeaders(): void {
		$this->assertFalse(PaceHeaders::configured(pace: ['maxCalls' => 4, 'perSeconds' => 1]));
		$this->assertTrue(PaceHeaders::configured(pace: ['minRemaining' => 500]));
		$this->assertTrue(PaceHeaders::configured(pace: ['remainingHeader' => 'X-Budget-Left']));
	}//end testOnlyAConfiguredPaceReadsHeaders()

	/**
	 * The default names match in any case; a Unix reset is kept as it is.
	 *
	 * @return void
	 */
	public function testTheDefaultHeadersAreRead(): void {
		$budget = PaceHeaders::budget(
			pace: ['minRemaining' => 500],
			headers: ['x-ratelimit-remaining' => ['400'], 'X-RATELIMIT-RESET' => [(string)(self::NOW + 60)]],
			now: self::NOW
		);

		$this->assertSame(['remaining' => 400, 'reset' => self::NOW + 60], $budget);
	}//end testTheDefaultHeadersAreRead()

	/**
	 * Configured names, a reset in seconds from now, and a reset as a date.
	 *
	 * @return void
	 */
	public function testConfiguredHeadersAndResetShapes(): void {
		$pace = ['remainingHeader' => 'X-Budget-Left', 'resetHeader' => 'X-Budget-Reset'];

		$this->assertSame(
			['remaining' => 12, 'reset' => self::NOW + 30],
			PaceHeaders::budget(pace: $pace, headers: ['X-Budget-Left' => '12', 'X-Budget-Reset' => '30'], now: self::NOW)
		);
		$this->assertSame(
			['remaining' => null, 'reset' => strtotime('2026-12-21T10:00:00Z')],
			PaceHeaders::budget(pace: $pace, headers: ['X-Budget-Reset' => '2026-12-21T10:00:00Z'], now: self::NOW)
		);
		$this->assertSame(
			['remaining' => null, 'reset' => null],
			PaceHeaders::budget(pace: $pace, headers: ['X-Budget-Left' => 'many', 'X-Budget-Reset' => 'soon'], now: self::NOW)
		);
	}//end testConfiguredHeadersAndResetShapes()

	/**
	 * Retry-After means the budget is spent until then.
	 *
	 * @return void
	 */
	public function testRetryAfterSpendsTheBudget(): void {
		$this->assertSame(
			['remaining' => 0, 'reset' => self::NOW + 120],
			PaceHeaders::budget(pace: ['minRemaining' => 1], headers: ['Retry-After' => '120', 'X-RateLimit-Remaining' => '900'], now: self::NOW)
		);
	}//end testRetryAfterSpendsTheBudget()

	/**
	 * A minimum below one, or none, is no minimum.
	 *
	 * @return void
	 */
	public function testTheMinimum(): void {
		$this->assertSame(500, PaceHeaders::minRemaining(pace: ['minRemaining' => '500']));
		$this->assertNull(PaceHeaders::minRemaining(pace: ['minRemaining' => 0]));
		$this->assertNull(PaceHeaders::minRemaining(pace: []));
	}//end testTheMinimum()

	/**
	 * Below the minimum the pacer holds the next call until the reset; above it, it spreads the calls.
	 *
	 * @return void
	 */
	public function testThePacerPausesBelowTheMinimum(): void {
		$nowMicros = (self::NOW * 1000000);
		$clock = new class($nowMicros) extends PacerClock {
			/**
			 * @param int $now The fixed time.
			 */
			public function __construct(private int $now) {
			}

			/**
			 * @return int
			 */
			public function nowMicros(): int {
				return $this->now;
			}
		};
		$caches = $this->createMock(ICacheFactory::class);
		$caches->method('isAvailable')->willReturn(false);
		$pacer = new SourcePacer(cacheFactory: $caches, clock: $clock);

		$low = ['pace' => ['minRemaining' => 500], 'rateLimitRemaining' => 400, 'rateLimitReset' => self::NOW + 60];
		$decision = $pacer->acquire(sourceKey: 'low', sourceData: $low, live: false);
		$this->assertFalse($decision->refused);
		$this->assertSame(60000000, $decision->waitMicros);

		$beyond = ['pace' => ['minRemaining' => 500, 'maxBackgroundWaitSeconds' => 30], 'rateLimitRemaining' => 400, 'rateLimitReset' => self::NOW + 60];
		$refused = $pacer->acquire(sourceKey: 'beyond', sourceData: $beyond, live: false);
		$this->assertTrue($refused->refused);
		$this->assertSame(60, $refused->retryAfterSeconds);

		$enough = ['pace' => ['minRemaining' => 500], 'rateLimitRemaining' => 600, 'rateLimitReset' => self::NOW + 60];
		$this->assertSame(0, $pacer->acquire(sourceKey: 'enough', sourceData: $enough, live: false)->waitMicros);
	}//end testThePacerPausesBelowTheMinimum()

	/**
	 * CallService stores the budget the configured headers announce on the source, clamped; an unconfigured pace is left alone.
	 *
	 * @return void
	 */
	public function testTheCallServiceStoresTheAnnouncedBudget(): void {
		$engine = (new \ReflectionClass(\OCA\Integriq\Service\CallService::class))->newInstanceWithoutConstructor();
		$apply = new \ReflectionMethod(\OCA\Integriq\Service\CallService::class, 'applyPaceHeaders');

		$run = ['data' => ['pace' => ['remainingHeader' => 'X-Left', 'resetHeader' => 'X-Reset', 'minRemaining' => 5]], 'changed' => false];
		$apply->invokeArgs($engine, [&$run, ['x-left' => ['3'], 'X-Reset' => ['30']]]);
		$this->assertTrue($run['changed']);
		$this->assertSame(3, $run['data']['rateLimitRemaining']);
		$this->assertEqualsWithDelta(time() + 30, $run['data']['rateLimitReset'], 2);

		$far = ['data' => ['pace' => ['minRemaining' => 5]], 'changed' => false];
		$apply->invokeArgs($engine, [&$far, ['X-RateLimit-Reset' => [(string)(time() + 999999)]]]);
		$this->assertLessThanOrEqual(time() + 86400, $far['data']['rateLimitReset']);

		$plain = ['data' => ['pace' => ['maxCalls' => 4, 'perSeconds' => 1]], 'changed' => false];
		$apply->invokeArgs($engine, [&$plain, ['X-RateLimit-Remaining' => ['3']]]);
		$this->assertSame(['data' => ['pace' => ['maxCalls' => 4, 'perSeconds' => 1]], 'changed' => false], $plain);
	}//end testTheCallServiceStoresTheAnnouncedBudget()
}//end class
