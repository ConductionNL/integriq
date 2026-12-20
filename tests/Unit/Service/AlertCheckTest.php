<?php

/**
 * Unit tests for AlertCheck: the window and the per-record value of one alert rule.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use DateTimeImmutable;
use OCA\Integriq\Service\AlertCheck;
use PHPUnit\Framework\TestCase;

/**
 * The window start and what each rule counts.
 */
class AlertCheckTest extends TestCase {

	public function testSinceIsNowMinusTheWindow(): void {
		$now = new DateTimeImmutable('2026-12-19T12:00:00Z');
		$check = new AlertCheck(subjectType: 'source', now: $now);
		$check->threshold = ['count' => 3, 'windowMinutes' => 15];
		$this->assertSame((new DateTimeImmutable('2026-12-19T11:45:00Z'))->getTimestamp(), $check->since());
		$this->assertSame('source', $check->subjectType);

	}//end testSinceIsNowMinusTheWindow()

	public function testAZeroWindowStartsNow(): void {
		$now = new DateTimeImmutable('2026-12-19T12:00:00Z');
		$this->assertSame($now->getTimestamp(), (new AlertCheck(subjectType: 's', now: $now))->since());

	}//end testAZeroWindowStartsNow()

	public function testFailedCallsCountsStatusFourHundredAndUp(): void {
		$check = new AlertCheck(subjectType: 'source', now: new DateTimeImmutable());
		$check->rule = 'failedCalls';
		$this->assertSame(1, $check->valueOf(['statusCode' => 400]));
		$this->assertSame(1, $check->valueOf(['statusCode' => '503']));
		$this->assertSame(0, $check->valueOf(['statusCode' => 399]));
		$this->assertSame(0, $check->valueOf([]));

	}//end testFailedCallsCountsStatusFourHundredAndUp()

	public function testFailedRunsCountsEveryRecord(): void {
		$check = new AlertCheck(subjectType: 'job', now: new DateTimeImmutable());
		$check->rule = 'failedRuns';
		$this->assertSame(1, $check->valueOf([]));

	}//end testFailedRunsCountsEveryRecord()

	public function testOtherRulesCountInvalidItems(): void {
		$check = new AlertCheck(subjectType: 'synchronization', now: new DateTimeImmutable());
		$check->rule = 'invalidObjects';
		$this->assertSame(7, $check->valueOf(['invalid' => '7']));
		$this->assertSame(0, $check->valueOf([]));

	}//end testOtherRulesCountInvalidItems()
}//end class
