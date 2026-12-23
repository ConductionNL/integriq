<?php

/**
 * Integriq RetryPolicy.
 *
 * The effective retry policy of an outbound call, and the pause before its
 * next attempt. Shared by CallService's synchronous retry loop and the
 * source-call flow step, so both read a Source's `retryPolicy` the same way.
 *
 * @category Service
 * @package  OCA\Integriq\Service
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
 * @spec openspec/specs/http-call-engine/spec.md#requirement-configurable-retry-policy-for-outbound-dispatch-req-007
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

/**
 * Resolves a retry policy and computes the pause before a retry.
 *
 * @spec openspec/specs/http-call-engine/spec.md#requirement-configurable-retry-policy-for-outbound-dispatch-req-007
 */
final class RetryPolicy {

	/**
	 * The built-in policy: one attempt, so retries stay opt-in per Source.
	 *
	 * @var array<string, mixed>
	 */
	public const DEFAULT_POLICY = [
		'maxAttempts' => 1,
		'backoffStrategy' => 'fixed',
		'baseDelayMs' => 500,
		'maxDelayMs' => 30000,
		'jitter' => false,
		'retryableStatusCodes' => [429, 502, 503, 504],
		'retryOnTimeout' => false,
	];

	/**
	 * The effective policy: the default, the Source's `retryPolicy`, then the caller's override, per key.
	 *
	 * @param array      $sourceData The Source's data.
	 * @param array|null $override   The caller's override, or null.
	 *
	 * @return array<string, mixed> The effective policy.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-configurable-retry-policy-for-outbound-dispatch-req-007
	 */
	public static function resolve(array $sourceData, ?array $override): array {
		$policy = self::overlay(policy: self::DEFAULT_POLICY, layer: $sourceData['retryPolicy'] ?? null);
		$policy = self::overlay(policy: $policy, layer: $override);
		$policy['maxAttempts'] = max(1, (int)$policy['maxAttempts']);
		if (is_array($policy['retryableStatusCodes']) === false) {
			$policy['retryableStatusCodes'] = self::DEFAULT_POLICY['retryableStatusCodes'];
		}

		$policy['retryableStatusCodes'] = array_map('intval', $policy['retryableStatusCodes']);

		return $policy;
	}//end resolve()

	/**
	 * Overlay the known keys of one layer onto a policy.
	 *
	 * @param array $policy The policy so far.
	 * @param mixed $layer  The layer, ignored unless it is an array.
	 *
	 * @return array<string, mixed> The policy with the layer applied.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
	 */
	private static function overlay(array $policy, mixed $layer): array {
		if (is_array($layer) === false) {
			return $policy;
		}

		return array_replace($policy, array_intersect_key($layer, $policy));
	}//end overlay()

	/**
	 * The backoff after a failed attempt, without jitter: `fixed` or capped `exponential`.
	 *
	 * @param array   $policy  The effective policy.
	 * @param integer $attempt The 1-based attempt that just failed.
	 *
	 * @return integer The delay in milliseconds.
	 *
	 * @spec openspec/specs/http-call-engine/spec.md#requirement-configurable-retry-policy-for-outbound-dispatch-req-007
	 */
	public static function backoffMs(array $policy, int $attempt): int {
		$base = max(0, (int)$policy['baseDelayMs']);
		if (($policy['backoffStrategy'] ?? 'fixed') !== 'exponential') {
			return $base;
		}

		return (int)min(($base * (2 ** max(0, ($attempt - 1)))), (int)$policy['maxDelayMs']);
	}//end backoffMs()

	/**
	 * The pause before the next attempt: the backoff, or the answer's `Retry-After` when longer, capped at `maxDelayMs`.
	 *
	 * @param array       $policy     The effective policy, with `attempt` set to the attempt that just failed.
	 * @param string|null $retryAfter The answer's `Retry-After` header (seconds or an HTTP date), or null.
	 *
	 * @return integer The pause in milliseconds.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
	 */
	public static function pauseMs(array $policy, ?string $retryAfter): int {
		$pause = max(self::backoffMs(policy: $policy, attempt: (int)($policy['attempt'] ?? 1)), self::retryAfterMs(header: $retryAfter));

		return min($pause, max(0, (int)$policy['maxDelayMs']));
	}//end pauseMs()

	/**
	 * A `Retry-After` header in milliseconds: delta seconds or an HTTP date; 0 when absent or unreadable.
	 *
	 * @param string|null $header The header value.
	 *
	 * @return integer The milliseconds to wait.
	 *
	 * @spec openspec/changes/integrations-as-flow-configuration/specs/flow-sync-steps/spec.md#requirement-a-source-call-retries-a-transient-provider-error-req-fss-007
	 */
	public static function retryAfterMs(?string $header): int {
		$value = trim((string)$header);
		if (ctype_digit($value) === true) {
			return ((int)$value * 1000);
		}

		$at = strtotime($value);
		if ($value === '' || $at === false) {
			return 0;
		}

		return (max(0, ($at - time())) * 1000);
	}//end retryAfterMs()
}//end class
