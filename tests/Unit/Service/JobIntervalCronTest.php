<?php

/**
 * SPDX-FileCopyrightText: 2027 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\JobIntervalCron;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A Job's interval as a five-field cron: only cadences a wall-clock cron keeps uniform.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */
#[CoversClass(JobIntervalCron::class)]
final class JobIntervalCronTest extends TestCase {

	/**
	 * Numeric intervals count as seconds; anything else is no interval.
	 *
	 * @return array<string, array{mixed, int}>
	 */
	public static function intervals(): array {
		return [
			'an int'              => [300, 300],
			'a numeric string'    => ['3600', 3600],
			'a float is cut down' => [90.7, 90],
			'a word'              => ['hourly', 0],
			'null'                => [null, 0],
			'an array'            => [[60], 0],
		];
	}//end intervals()

	/**
	 * The interval a Job stores is read as whole seconds, and 0 when it is not a number.
	 *
	 * @param mixed $interval The stored interval.
	 * @param int   $expected The seconds it stands for.
	 *
	 * @return void
	 */
	#[DataProvider('intervals')]
	public function testSecondsOfReadsANumericInterval(mixed $interval, int $expected): void {
		self::assertSame(expected: $expected, actual: (new JobIntervalCron())->secondsOf(interval: $interval));
	}//end testSecondsOfReadsANumericInterval()

	/**
	 * Known cadences map to the cron a person would write.
	 *
	 * @return void
	 */
	public function testCronForAKnownCadence(): void {
		$cron = new JobIntervalCron();

		self::assertSame(expected: '* * * * *', actual: $cron->cronFor(seconds: 60));
		self::assertSame(expected: '*/15 * * * *', actual: $cron->cronFor(seconds: 900));
		self::assertSame(expected: '0 * * * *', actual: $cron->cronFor(seconds: 3600));
		self::assertSame(expected: '0 */6 * * *', actual: $cron->cronFor(seconds: 21600));
		self::assertSame(expected: '0 0 * * *', actual: $cron->cronFor(seconds: 86400));
	}//end testCronForAKnownCadence()

	/**
	 * A cadence whose step does not divide its unit has no uniform cron, so it is refused.
	 *
	 * @return void
	 */
	public function testCronForRefusesACadenceACronCannotKeep(): void {
		$cron = new JobIntervalCron();

		// Every 7 minutes would fire at :56 and then :00, a 4-minute gap once an hour.
		self::assertNull(actual: $cron->cronFor(seconds: 420));
		// Every 5 hours would leave a 4-hour gap at midnight.
		self::assertNull(actual: $cron->cronFor(seconds: 18000));
		self::assertNull(actual: $cron->cronFor(seconds: 0));
		self::assertNull(actual: $cron->cronFor(seconds: 30));
		self::assertNull(actual: $cron->cronFor(seconds: 172800));
	}//end testCronForRefusesACadenceACronCannotKeep()

	/**
	 * Every expressible interval has a cron that fires at exactly that uniform cadence.
	 *
	 * Reads each cron back: a `*\/N` step must divide its unit (60 minutes or 24 hours)
	 * and the step times the unit's length must equal the interval.
	 *
	 * @return void
	 */
	public function testEveryExpressibleIntervalIsAUniformCadence(): void {
		$cron      = new JobIntervalCron();
		$intervals = $cron->expressibleIntervals();

		self::assertContains(needle: 60, haystack: $intervals);
		self::assertContains(needle: 86400, haystack: $intervals);
		self::assertSame(expected: $intervals, actual: array_values(array_unique($intervals)));

		foreach ($intervals as $seconds) {
			$expression = $cron->cronFor(seconds: $seconds);
			self::assertIsString(actual: $expression, message: "interval $seconds has a cron");
			self::assertSame(
				expected: $seconds,
				actual: $this->uniformPeriodOf(expression: $expression),
				message: "cron '$expression' fires every $seconds seconds"
			);
		}
	}//end testEveryExpressibleIntervalIsAUniformCadence()

	/**
	 * The period in seconds of a minute- or hour-stepped cron, or -1 when it is not uniform.
	 *
	 * @param string $expression The five-field cron.
	 *
	 * @return int
	 */
	private function uniformPeriodOf(string $expression): int {
		[$minute, $hour, $day, $month, $weekday] = explode(' ', $expression);
		if ($day !== '*' || $month !== '*' || $weekday !== '*') {
			return -1;
		}

		if ($hour === '*' && $minute === '0') {
			return 3600;
		}

		if ($hour === '*') {
			return 60 * $this->stepOf(field: $minute, unit: 60);
		}

		if ($minute !== '0') {
			return -1;
		}

		if ($hour === '0') {
			return 86400;
		}

		return 3600 * $this->stepOf(field: $hour, unit: 24);
	}//end uniformPeriodOf()

	/**
	 * The step of a `*` or `*\/N` field, or -1 when N does not divide the unit.
	 *
	 * @param string $field The cron field.
	 * @param int    $unit  How many values the field has (60 minutes, 24 hours).
	 *
	 * @return int
	 */
	private function stepOf(string $field, int $unit): int {
		if ($field === '*') {
			return 1;
		}

		if (preg_match('#^\*/(\d+)$#', $field, $match) !== 1) {
			return -1;
		}

		$step = (int)$match[1];
		if ($step > 0 && $unit % $step === 0) {
			return $step;
		}

		return -1;
	}//end stepOf()
}//end class
