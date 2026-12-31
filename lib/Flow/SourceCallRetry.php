<?php

/**
 * Integriq SourceCallRetry.
 *
 * Retries one source-call step's call while the answer is a transient
 * provider error (by default 429, 502, 503 or 504), as the Source's
 * `retryPolicy` and the step's own `retryPolicy` allow, pausing for the
 * backoff or the answer's `Retry-After`, whichever is longer.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCA\Integriq\Service\RetryPolicy;
use OCA\OpenRegister\Db\ObjectEntity;

/**
 * Retries a settled source call on a transient provider error.
 *
 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
 */
final class SourceCallRetry {

	/**
	 * Constructor.
	 *
	 * @param array         $policy The effective retry policy.
	 * @param callable|null $pause  Takes the pause in milliseconds; null sleeps.
	 */
	public function __construct(
		private readonly array $policy,
		private readonly mixed $pause = null,
	) {

	}//end __construct()

	/**
	 * The retry of a call to a Source: its `retryPolicy`, overridden per key by the step's `retryPolicy`.
	 *
	 * @param ObjectEntity $source The Source called.
	 * @param array        $config The step's configuration.
	 *
	 * @return self The retry.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) RetryPolicy is a stateless helper shared with CallService.
	 */
	public static function forSource(ObjectEntity $source, array $config): self {
		$override = $config['retryPolicy'] ?? null;
		if (is_array($override) === false) {
			$override = null;
		}

		return new self(policy: RetryPolicy::resolve(sourceData: (array)$source->getObject(), override: $override));
	}//end forSource()

	/**
	 * Settle a call again while it is a transient error and attempts are left.
	 *
	 * @param array    $settled The first settled call ({ok, value|error}).
	 * @param callable $again   Makes the call again and returns it settled.
	 *
	 * @return array The last settled call.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
	 */
	public function settle(array $settled, callable $again): array {
		$attempt = 1;
		while ($this->retries(settled: $settled, attempt: $attempt) === true) {
			$this->wait(settled: $settled, attempt: $attempt);
			$settled = $again();
			$attempt++;
		}

		return $settled;
	}//end settle()

	/**
	 * Whether the settled call is a transient error with attempts left.
	 *
	 * @param array   $settled The settled call.
	 * @param integer $attempt The attempt it was.
	 *
	 * @return boolean Whether to try again.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
	 */
	private function retries(array $settled, int $attempt): bool {
		if ($attempt >= $this->policy['maxAttempts']) {
			return false;
		}

		return in_array(self::statusOf(settled: $settled), $this->policy['retryableStatusCodes'], true);
	}//end retries()

	/**
	 * Pause before the next attempt.
	 *
	 * @param array   $settled The settled call that failed.
	 * @param integer $attempt The attempt it was.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) RetryPolicy is a stateless helper shared with CallService.
	 */
	private function wait(array $settled, int $attempt): void {
		$milliseconds = RetryPolicy::pauseMs(policy: ['attempt' => $attempt] + $this->policy, retryAfter: self::retryAfterOf(settled: $settled));
		if ($this->pause !== null) {
			($this->pause)($milliseconds);
			return;
		}

		usleep($milliseconds * 1000);
	}//end wait()

	/**
	 * The status of a settled call, or null when it has none.
	 *
	 * @param array $settled The settled call.
	 *
	 * @return integer|null The status.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
	 */
	public static function statusOf(array $settled): ?int {
		$body = self::callLogBody(settled: $settled);
		$status = $body['statusCode'] ?? ($body['response']['statusCode'] ?? null);
		if (is_numeric($status) === false) {
			return null;
		}

		return (int)$status;
	}//end statusOf()

	/**
	 * The `Retry-After` header of a settled call, or null.
	 *
	 * @param array $settled The settled call.
	 *
	 * @return string|null The header value.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
	 */
	public static function retryAfterOf(array $settled): ?string {
		$headers = (array)(self::callLogBody(settled: $settled)['response']['headers'] ?? []);
		foreach ($headers as $name => $value) {
			if (strtolower((string)$name) === 'retry-after') {
				return (string)current((array)$value);
			}
		}

		return null;
	}//end retryAfterOf()

	/**
	 * The call log data of a settled call; empty when it did not settle with one.
	 *
	 * @param array $settled The settled call.
	 *
	 * @return array The call log data.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
	 */
	private static function callLogBody(array $settled): array {
		$value = $settled['value'] ?? null;
		if (($settled['ok'] ?? false) !== true || $value instanceof ObjectEntity === false) {
			return [];
		}

		return (array)$value->getObject();
	}//end callLogBody()
}//end class
