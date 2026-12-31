<?php

/**
 * Reads the request budget a source announces in its response headers, under the names the source configures.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Call;

/**
 * A source opts in with `pace.remainingHeader`, `pace.resetHeader` or
 * `pace.minRemaining`. The header names default to `X-RateLimit-Remaining` and
 * `X-RateLimit-Reset` and match in any case. The reset is read as a Unix time
 * (a number from 10^9 up), as seconds from now (a smaller number), or as a
 * date (`Mon, 21 Dec 2026 10:00:00 GMT`, ISO 8601). A `Retry-After` header
 * means the budget is spent until then.
 *
 * {@see SourcePacer} pauses the source's calls until the reset once the
 * remaining budget is below `pace.minRemaining`.
 *
 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-a-source-pauses-on-a-rate-limit-header-req-src-budget
 */
final class PaceHeaders {

	public const DEFAULT_REMAINING_HEADER = 'X-RateLimit-Remaining';

	public const DEFAULT_RESET_HEADER = 'X-RateLimit-Reset';

	private const UNIX_TIME_FLOOR = 1000000000;

	/**
	 * Whether the source's pace reads its budget from response headers.
	 *
	 * @param array<string, mixed> $pace The source's `pace`.
	 *
	 * @return bool
	 */
	public static function configured(array $pace): bool {
		return isset($pace['remainingHeader']) === true
			|| isset($pace['resetHeader']) === true
			|| isset($pace['minRemaining']) === true;
	}//end configured()

	/**
	 * The remaining calls and the reset time (Unix seconds) the response announces; null where it says nothing.
	 *
	 * @param array<string, mixed> $pace    The source's `pace`.
	 * @param array<string, mixed> $headers The response headers; values a string or a list.
	 * @param int                  $now     The current Unix time.
	 *
	 * @return array{remaining: int|null, reset: int|null}
	 */
	public static function budget(array $pace, array $headers, int $now): array {
		$retryAfter = self::header(headers: $headers, name: 'Retry-After');
		if ($retryAfter !== null) {
			$until = self::moment(value: $retryAfter, now: $now);
			if ($until !== null) {
				return ['remaining' => 0, 'reset' => $until];
			}
		}

		$remaining = self::header(headers: $headers, name: (string)($pace['remainingHeader'] ?? self::DEFAULT_REMAINING_HEADER));
		$reset = self::header(headers: $headers, name: (string)($pace['resetHeader'] ?? self::DEFAULT_RESET_HEADER));

		$budget = ['remaining' => null, 'reset' => null];
		if ($remaining !== null && is_numeric($remaining) === true) {
			$budget['remaining'] = max(0, (int)$remaining);
		}

		if ($reset !== null) {
			$budget['reset'] = self::moment(value: $reset, now: $now);
		}

		return $budget;
	}//end budget()

	/**
	 * The minimum remaining budget below which calls pause, or null when not set.
	 *
	 * @param array<string, mixed> $pace The source's `pace`.
	 *
	 * @return int|null
	 */
	public static function minRemaining(array $pace): ?int {
		$minimum = ($pace['minRemaining'] ?? null);
		if (is_numeric($minimum) === false || (int)$minimum < 1) {
			return null;
		}

		return (int)$minimum;
	}//end minRemaining()

	/**
	 * A header's first value, matched in any case, or null.
	 *
	 * @param array<string, mixed> $headers The headers.
	 * @param string               $name    The header name.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/source-sync-generics/specs/source-management/spec.md#requirement-a-source-pauses-on-a-rate-limit-header-req-src-budget
	 * @spec openspec/changes/sync-cursor-header-pagination/specs/synchronization-engine/spec.md#requirement-a-synchronization-follows-a-next-page-cursor-from-a-response-header
	 */
	public static function header(array $headers, string $name): ?string {
		$wanted = strtolower(trim($name));
		foreach ($headers as $key => $value) {
			if (strtolower((string)$key) !== $wanted) {
				continue;
			}

			if (is_array($value) === true) {
				$value = reset($value);
			}

			if (is_scalar($value) === false || trim((string)$value) === '') {
				return null;
			}

			return trim((string)$value);
		}

		return null;
	}//end header()

	/**
	 * A reset value as Unix seconds: a Unix time, seconds from now, or a date.
	 *
	 * @param string $value The header value.
	 * @param int    $now   The current Unix time.
	 *
	 * @return int|null
	 */
	private static function moment(string $value, int $now): ?int {
		if (is_numeric($value) === true) {
			$number = (int)ceil((float)$value);
			if ($number < 0) {
				return null;
			}

			if ($number >= self::UNIX_TIME_FLOOR) {
				return $number;
			}

			return ($now + $number);
		}

		$parsed = strtotime($value);
		if ($parsed === false) {
			return null;
		}

		return $parsed;
	}//end moment()
}//end class
