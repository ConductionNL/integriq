<?php

/**
 * Unit tests for RateLimitCheck: when a consumer has a rate limit or a quota, and its window limit.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\RateLimit
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\RateLimit;

use OCA\Integriq\Service\RateLimit\RateLimitCheck;
use PHPUnit\Framework\TestCase;

/**
 * Only a complete, positive configuration counts.
 */
class RateLimitCheckTest extends TestCase {

	public function testACompleteRateLimitCounts(): void {
		$check = new RateLimitCheck(consumerKey: 'c', rateLimit: ['requestsPerWindow' => '60', 'windowSeconds' => 60], quota: null);
		$this->assertTrue($check->hasRateLimit());
		$this->assertSame(60, $check->windowLimit());
		$this->assertFalse($check->hasQuota());

	}//end testACompleteRateLimitCounts()

	public function testAnIncompleteOrZeroRateLimitDoesNot(): void {
		foreach ([null, [], ['requestsPerWindow' => 10], ['windowSeconds' => 10], ['requestsPerWindow' => 0, 'windowSeconds' => 10], ['requestsPerWindow' => 10, 'windowSeconds' => -1]] as $rateLimit) {
			$check = new RateLimitCheck(consumerKey: 'c', rateLimit: $rateLimit, quota: null);
			$this->assertFalse($check->hasRateLimit(), json_encode($rateLimit));
			$this->assertNull($check->windowLimit());
		}

	}//end testAnIncompleteOrZeroRateLimitDoesNot()

	public function testAQuotaNeedsAPositiveLimitAndAKnownPeriod(): void {
		foreach (['hour', 'day', 'month'] as $period) {
			$this->assertTrue((new RateLimitCheck(consumerKey: 'c', rateLimit: null, quota: ['limit' => 5, 'period' => $period]))->hasQuota(), $period);
		}

		$this->assertFalse((new RateLimitCheck(consumerKey: 'c', rateLimit: null, quota: ['limit' => 5, 'period' => 'week']))->hasQuota());
		$this->assertFalse((new RateLimitCheck(consumerKey: 'c', rateLimit: null, quota: ['limit' => 0, 'period' => 'day']))->hasQuota());
		$this->assertFalse((new RateLimitCheck(consumerKey: 'c', rateLimit: null, quota: ['period' => 'day']))->hasQuota());
		$this->assertFalse((new RateLimitCheck(consumerKey: 'c', rateLimit: null, quota: null))->hasQuota());

	}//end testAQuotaNeedsAPositiveLimitAndAKnownPeriod()
}//end class
