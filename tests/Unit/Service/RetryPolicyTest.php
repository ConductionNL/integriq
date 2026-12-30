<?php

/**
 * The retry policy layers source settings and a call's override over the defaults, and works out the pause between attempts.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-configurable-retry-policy-for-outbound-dispatch-req-007
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\RetryPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Resolution, backoff and Retry-After handling of the retry policy.
 */
#[CoversClass(RetryPolicy::class)]
final class RetryPolicyTest extends TestCase {

	// phpcs:disable PEAR.Commenting.FunctionComment.Missing -- arrange/act/assert PHPUnit conventions.

	public function testWithoutAnyLayerTheDefaultsApply(): void {
		$this->assertSame(expected: RetryPolicy::DEFAULT_POLICY, actual: RetryPolicy::resolve(sourceData: [], override: null));
	}//end testWithoutAnyLayerTheDefaultsApply()

	public function testTheOverrideBeatsTheSourceWhichBeatsTheDefaults(): void {
		$policy = RetryPolicy::resolve(
			sourceData: ['retryPolicy' => ['maxAttempts' => 3, 'baseDelayMs' => 100]],
			override: ['baseDelayMs' => 250]
		);

		$this->assertSame(expected: 3, actual: $policy['maxAttempts']);
		$this->assertSame(expected: 250, actual: $policy['baseDelayMs']);
		$this->assertSame(expected: 30000, actual: $policy['maxDelayMs']);
	}//end testTheOverrideBeatsTheSourceWhichBeatsTheDefaults()

	public function testUnknownKeysInALayerAreIgnored(): void {
		$policy = RetryPolicy::resolve(sourceData: ['retryPolicy' => ['colour' => 'red']], override: ['speed' => 9]);

		$this->assertArrayNotHasKey(key: 'colour', array: $policy);
		$this->assertArrayNotHasKey(key: 'speed', array: $policy);
	}//end testUnknownKeysInALayerAreIgnored()

	public function testTheNumberOfAttemptsIsAtLeastOne(): void {
		$policy = RetryPolicy::resolve(sourceData: [], override: ['maxAttempts' => 0]);

		$this->assertSame(expected: 1, actual: $policy['maxAttempts']);
	}//end testTheNumberOfAttemptsIsAtLeastOne()

	public function testRetryableStatusCodesBecomeIntegersAndFallBackWhenNotAList(): void {
		$cast = RetryPolicy::resolve(sourceData: [], override: ['retryableStatusCodes' => ['429', '503']]);
		$fallback = RetryPolicy::resolve(sourceData: [], override: ['retryableStatusCodes' => 'oops']);

		$this->assertSame(expected: [429, 503], actual: $cast['retryableStatusCodes']);
		$this->assertSame(expected: [429, 502, 503, 504], actual: $fallback['retryableStatusCodes']);
	}//end testRetryableStatusCodesBecomeIntegersAndFallBackWhenNotAList()

	public function testAFixedBackoffIsTheBaseDelayWhateverTheAttempt(): void {
		$policy = ['backoffStrategy' => 'fixed', 'baseDelayMs' => 500, 'maxDelayMs' => 30000];

		$this->assertSame(expected: 500, actual: RetryPolicy::backoffMs(policy: $policy, attempt: 1));
		$this->assertSame(expected: 500, actual: RetryPolicy::backoffMs(policy: $policy, attempt: 5));
	}//end testAFixedBackoffIsTheBaseDelayWhateverTheAttempt()

	public function testAnExponentialBackoffDoublesAndStopsAtTheMaximum(): void {
		$policy = ['backoffStrategy' => 'exponential', 'baseDelayMs' => 500, 'maxDelayMs' => 3000];

		$this->assertSame(expected: 500, actual: RetryPolicy::backoffMs(policy: $policy, attempt: 1));
		$this->assertSame(expected: 1000, actual: RetryPolicy::backoffMs(policy: $policy, attempt: 2));
		$this->assertSame(expected: 2000, actual: RetryPolicy::backoffMs(policy: $policy, attempt: 3));
		$this->assertSame(expected: 3000, actual: RetryPolicy::backoffMs(policy: $policy, attempt: 4));
		$this->assertSame(expected: 3000, actual: RetryPolicy::backoffMs(policy: $policy, attempt: 20));
	}//end testAnExponentialBackoffDoublesAndStopsAtTheMaximum()

	public function testRetryAfterInSecondsBecomesMilliseconds(): void {
		$this->assertSame(expected: 7000, actual: RetryPolicy::retryAfterMs(header: '7'));
		$this->assertSame(expected: 0, actual: RetryPolicy::retryAfterMs(header: '0'));
	}//end testRetryAfterInSecondsBecomesMilliseconds()

	public function testRetryAfterAsAnHttpDateCountsDownToThatMoment(): void {
		$in = RetryPolicy::retryAfterMs(header: gmdate(format: 'D, d M Y H:i:s \G\M\T', timestamp: (time() + 120)));
		$past = RetryPolicy::retryAfterMs(header: gmdate(format: 'D, d M Y H:i:s \G\M\T', timestamp: (time() - 120)));

		$this->assertGreaterThan(minimum: 115000, actual: $in);
		$this->assertLessThanOrEqual(maximum: 120000, actual: $in);
		$this->assertSame(expected: 0, actual: $past);
	}//end testRetryAfterAsAnHttpDateCountsDownToThatMoment()

	public function testAMissingOrUnreadableRetryAfterIsZero(): void {
		$this->assertSame(expected: 0, actual: RetryPolicy::retryAfterMs(header: null));
		$this->assertSame(expected: 0, actual: RetryPolicy::retryAfterMs(header: ''));
		$this->assertSame(expected: 0, actual: RetryPolicy::retryAfterMs(header: 'soon'));
	}//end testAMissingOrUnreadableRetryAfterIsZero()

	public function testThePauseIsTheLongerOfBackoffAndRetryAfterButNeverAboveTheMaximum(): void {
		$policy = ['backoffStrategy' => 'fixed', 'baseDelayMs' => 500, 'maxDelayMs' => 5000, 'attempt' => 1];

		$this->assertSame(expected: 2000, actual: RetryPolicy::pauseMs(policy: $policy, retryAfter: '2'));
		$this->assertSame(expected: 500, actual: RetryPolicy::pauseMs(policy: $policy, retryAfter: null));
		$this->assertSame(expected: 5000, actual: RetryPolicy::pauseMs(policy: $policy, retryAfter: '60'));
	}//end testThePauseIsTheLongerOfBackoffAndRetryAfterButNeverAboveTheMaximum()
}//end class
