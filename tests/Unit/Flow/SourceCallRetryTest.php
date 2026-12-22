<?php

/**
 * Tests for SourceCallRetry and RetryPolicy.
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Flow;

use OCA\Integriq\Flow\SourceCallRetry;
use OCA\Integriq\Service\RetryPolicy;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;

/**
 * A source call retries a transient provider error, as its policy allows.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
 */
class SourceCallRetryTest extends TestCase {

	/**
	 * A 503 then a 200: one retry, paused for the backoff.
	 *
	 * @return void
	 */
	public function testA503ThenA200IsRetriedOnce(): void {
		$pauses = [];
		$retry = new SourceCallRetry(
			policy: RetryPolicy::resolve(sourceData: ['retryPolicy' => ['maxAttempts' => 4, 'baseDelayMs' => 250]], override: null),
			pause: static function (int $ms) use (&$pauses): void {
				$pauses[] = $ms;
			}
		);
		$calls = 0;

		$settled = $retry->settle(settled: $this->settled(status: 503), again: function () use (&$calls): array {
			$calls++;
			return $this->settled(status: 200);
		});

		$this->assertSame(1, $calls);
		$this->assertSame([250], $pauses);
		$this->assertSame(200, SourceCallRetry::statusOf(settled: $settled));
	}//end testA503ThenA200IsRetriedOnce()

	/**
	 * A persistent 503 is tried `maxAttempts` times in all, with exponential backoff.
	 *
	 * @return void
	 */
	public function testAPersistentErrorStopsAtMaxAttemptsWithExponentialBackoff(): void {
		$pauses = [];
		$policy = ['maxAttempts' => 4, 'baseDelayMs' => 100, 'backoffStrategy' => 'exponential', 'maxDelayMs' => 300];
		$retry = new SourceCallRetry(
			policy: RetryPolicy::resolve(sourceData: ['retryPolicy' => $policy], override: null),
			pause: static function (int $ms) use (&$pauses): void {
				$pauses[] = $ms;
			}
		);

		$settled = $retry->settle(settled: $this->settled(status: 503), again: fn (): array => $this->settled(status: 503));

		$this->assertSame([100, 200, 300], $pauses, 'Three retries after the first attempt, the last capped at maxDelayMs.');
		$this->assertSame(503, SourceCallRetry::statusOf(settled: $settled));
	}//end testAPersistentErrorStopsAtMaxAttemptsWithExponentialBackoff()

	/**
	 * A 429's Retry-After wins over a shorter backoff, and is capped at maxDelayMs.
	 *
	 * @return void
	 */
	public function testRetryAfterIsHonouredAndCapped(): void {
		$pauses = [];
		$retry = new SourceCallRetry(
			policy: RetryPolicy::resolve(sourceData: ['retryPolicy' => ['maxAttempts' => 3, 'baseDelayMs' => 100, 'maxDelayMs' => 5000]], override: null),
			pause: static function (int $ms) use (&$pauses): void {
				$pauses[] = $ms;
			}
		);
		$answers = [$this->settled(status: 429, retryAfter: '60'), $this->settled(status: 200)];

		$retry->settle(settled: $this->settled(status: 429, retryAfter: '2'), again: static function () use (&$answers): array {
			return array_shift($answers);
		});

		$this->assertSame([2000, 5000], $pauses);
	}//end testRetryAfterIsHonouredAndCapped()

	/**
	 * Without a policy (the default, one attempt) and on a non-transient status, nothing is retried.
	 *
	 * @return void
	 */
	public function testNoPolicyAndNonTransientStatusesAreNotRetried(): void {
		$never = function (): array {
			$this->fail('No retry was expected.');
		};

		$default = new SourceCallRetry(policy: RetryPolicy::resolve(sourceData: [], override: null));
		$this->assertSame(503, SourceCallRetry::statusOf(settled: $default->settle(settled: $this->settled(status: 503), again: $never)));

		$policy = RetryPolicy::resolve(sourceData: ['retryPolicy' => ['maxAttempts' => 5]], override: null);
		$this->assertSame(404, SourceCallRetry::statusOf(settled: (new SourceCallRetry(policy: $policy))->settle(settled: $this->settled(status: 404), again: $never)));
		$failed = ['ok' => false, 'error' => new \RuntimeException('dns')];
		$this->assertSame($failed, (new SourceCallRetry(policy: $policy))->settle(settled: $failed, again: $never));
	}//end testNoPolicyAndNonTransientStatusesAreNotRetried()

	/**
	 * The step's override wins per key over the Source's policy; unknown keys are ignored.
	 *
	 * @return void
	 */
	public function testTheOverrideWinsPerKey(): void {
		$policy = RetryPolicy::resolve(
			sourceData: ['retryPolicy' => ['maxAttempts' => 4, 'baseDelayMs' => 10, 'nonsense' => true]],
			override: ['maxAttempts' => '2']
		);

		$this->assertSame(2, $policy['maxAttempts']);
		$this->assertSame(10, $policy['baseDelayMs']);
		$this->assertArrayNotHasKey('nonsense', $policy);
		$this->assertSame([429, 502, 503, 504], $policy['retryableStatusCodes']);
	}//end testTheOverrideWinsPerKey()

	/**
	 * A Retry-After HTTP date counts down from now; garbage is no wait.
	 *
	 * @return void
	 */
	public function testRetryAfterDateAndGarbage(): void {
		$inTen = gmdate('D, d M Y H:i:s \G\M\T', (time() + 10));

		$this->assertGreaterThanOrEqual(8000, RetryPolicy::retryAfterMs(header: $inTen));
		$this->assertLessThanOrEqual(10000, RetryPolicy::retryAfterMs(header: $inTen));
		$this->assertSame(0, RetryPolicy::retryAfterMs(header: 'soon'));
		$this->assertSame(0, RetryPolicy::retryAfterMs(header: null));
	}//end testRetryAfterDateAndGarbage()

	/**
	 * The Jira and Tempo package sources retry a transient error, and the optional watchers read continues on error.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#scenario-a-persistent-error-on-an-optional-read-lets-the-item-through
	 *
	 * @return void
	 */
	public function testTheJiraTempoPackageRetriesAndKeepsGoingOnAnOptionalRead(): void {
		$root = dirname(__DIR__, 3).'/configurations/atlassian-jira-tempo';
		foreach (['jira-cloud', 'tempo-cloud'] as $slug) {
			$source = json_decode((string)file_get_contents("$root/sources/$slug.json"), true);
			$policy = RetryPolicy::resolve(sourceData: $source, override: null);
			$this->assertGreaterThan(1, $policy['maxAttempts'], "$slug retries");
			$this->assertSame([429, 502, 503, 504], $policy['retryableStatusCodes']);
		}

		$flow = json_decode((string)file_get_contents("$root/flows/jira-issue-children.json"), true);
		$watchers = array_values(array_filter($flow['nodes'], static fn (array $node): bool => $node['id'] === 'watchers-call'))[0];
		$this->assertSame('continue', $watchers['config']['onError']);
	}//end testTheJiraTempoPackageRetriesAndKeepsGoingOnAnOptionalRead()

	/**
	 * A settled call as the concurrent pass returns one.
	 *
	 * @param int         $status     The status.
	 * @param string|null $retryAfter The Retry-After header, or null.
	 *
	 * @return array The settled call.
	 */
	private function settled(int $status, ?string $retryAfter = null): array {
		$headers = ['Content-Type' => ['application/json']];
		if ($retryAfter !== null) {
			$headers['Retry-After'] = [$retryAfter];
		}

		$log = new ObjectEntity();
		$log->setObject(['statusCode' => $status, 'response' => ['statusCode' => $status, 'headers' => $headers, 'body' => '{}']]);

		return ['ok' => true, 'value' => $log];
	}//end settled()
}//end class
