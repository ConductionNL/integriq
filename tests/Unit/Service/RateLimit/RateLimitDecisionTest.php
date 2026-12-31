<?php

/**
 * Unit tests for RateLimitDecision.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\RateLimit
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/consumer-management/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\RateLimit;

use OCA\Integriq\Service\RateLimit\RateLimitDecision;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Tests the response headers a rate limit decision produces.
 */
#[CoversClass(RateLimitDecision::class)]
class RateLimitDecisionTest extends TestCase
{
    /**
     * An allowed call under a limit reports the limit, what remains and the reset.
     *
     * @return void
     */
    public function testAllowedCallReportsRateLimitHeaders(): void
    {
        $decision = new RateLimitDecision(true, true, 10, 7, 30);

        $this->assertSame(
            ['RateLimit-Limit' => '10', 'RateLimit-Remaining' => '7', 'RateLimit-Reset' => '30'],
            $decision->toHeaders()
        );
    }//end testAllowedCallReportsRateLimitHeaders()

    /**
     * A rejected call adds Retry-After to the limit headers.
     *
     * @return void
     */
    public function testRejectedCallAddsRetryAfter(): void
    {
        $decision = new RateLimitDecision(false, true, 10, 0, 30, 12, RateLimitDecision::REASON_RATE_LIMIT);

        $headers = $decision->toHeaders();

        $this->assertSame('10', $headers['RateLimit-Limit']);
        $this->assertSame('0', $headers['RateLimit-Remaining']);
        $this->assertSame('12', $headers['Retry-After']);
    }//end testRejectedCallAddsRetryAfter()

    /**
     * An allowed call never carries Retry-After, even when a value is set.
     *
     * @return void
     */
    public function testAllowedCallHasNoRetryAfter(): void
    {
        $decision = new RateLimitDecision(true, true, 10, 5, 30, 12);

        $this->assertArrayNotHasKey('Retry-After', $decision->toHeaders());
    }//end testAllowedCallHasNoRetryAfter()

    /**
     * Without a configured limit there are no rate limit headers.
     *
     * @return void
     */
    public function testNoLimitProducesNoRateLimitHeaders(): void
    {
        $this->assertSame([], (new RateLimitDecision(true))->toHeaders());
        $this->assertSame([], (new RateLimitDecision(true, false, 10, 5, 30))->toHeaders());
    }//end testNoLimitProducesNoRateLimitHeaders()

    /**
     * A missing remaining count and reset read as zero.
     *
     * @return void
     */
    public function testMissingRemainingAndResetDefaultToZero(): void
    {
        $headers = (new RateLimitDecision(true, true, 10))->toHeaders();

        $this->assertSame('0', $headers['RateLimit-Remaining']);
        $this->assertSame('0', $headers['RateLimit-Reset']);
    }//end testMissingRemainingAndResetDefaultToZero()
}//end class
