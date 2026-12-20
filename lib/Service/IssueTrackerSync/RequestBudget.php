<?php

/**
 * The request budget of the issue-tracker sync: pause below a floor of remaining requests.
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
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

namespace OCA\Integriq\Service\IssueTrackerSync;

/**
 * REQ-ITS-002: the GitHub quota is shared, so a run pauses when `X-RateLimit-Remaining`
 * drops below the floor (default 500) and makes no further call before `X-RateLimit-Reset`.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
 */
final class RequestBudget {
	/**
	 * The default floor of remaining requests.
	 */
	public const DEFAULT_FLOOR = 500;

	/**
	 * Unix time before which no call may be made; 0 when not paused.
	 *
	 * @var integer
	 */
	private int $pausedUntil = 0;

	/**
	 * Constructor.
	 *
	 * @param integer $floor The floor of remaining requests.
	 */
	public function __construct(private readonly int $floor=self::DEFAULT_FLOOR) {
	}//end __construct()

	/**
	 * Record the rate-limit headers of a response.
	 *
	 * @param array<string, string|list<string>> $headers The response headers (any case).
	 *
	 * @return string|null Why the run pauses, or null when it may go on.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	public function observe(array $headers): ?string {
		$lower = array_change_key_case($headers, CASE_LOWER);
		$remaining = self::first(value: $lower['x-ratelimit-remaining'] ?? null);
		$reset     = self::first(value: $lower['x-ratelimit-reset'] ?? null);
		if ($remaining === null || $reset === null || (int) $remaining >= $this->floor) {
			return null;
		}

		$this->pausedUntil = (int) $reset;
		$until = gmdate('Y-m-d\TH:i:s\Z', (int) $reset);
		return 'GitHub requests remaining ('.(int) $remaining.') below the floor ('.$this->floor.'); pausing until '.$until.'.';
	}//end observe()

	/**
	 * Whether a call may be made now.
	 *
	 * @param integer $now The current Unix time.
	 *
	 * @return boolean
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	public function mayCall(int $now): bool {
		return $now >= $this->pausedUntil;
	}//end mayCall()

	/**
	 * The Unix time the pause ends (0 when not paused).
	 *
	 * @return integer
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	public function pausedUntil(): int {
		return $this->pausedUntil;
	}//end pausedUntil()

	/**
	 * The first value of a header.
	 *
	 * @param string|list<string>|null $value The header value.
	 *
	 * @return string|null
	 */
	private static function first(string|array|null $value): ?string {
		if (is_array($value) === true) {
			$value = $value[0] ?? null;
		}

		if ($value === null || is_numeric($value) === false) {
			return null;
		}

		return $value;
	}//end first()
}//end class
