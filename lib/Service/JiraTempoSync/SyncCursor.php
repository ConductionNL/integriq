<?php

/**
 * The incremental cursor of the Jira and Tempo synchronisations.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\JiraTempoSync;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use Exception;

/**
 * Turns a stored cursor into the remote's own selection (design D4).
 *
 * The cursor is the latest `updated` (Jira) or `updatedAt` (Tempo) of a complete
 * fetch, as an ISO 8601 string with its offset. Without one the sync starts at the
 * end of the dump the historical load came from (backfill, task 3.3). Each read
 * starts one minute before the cursor; the overlap re-reads a few objects, which
 * the upsert then skips as unchanged.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class SyncCursor {
	/**
	 * The end of the dump the historical load came from.
	 */
	public const BACKFILL_FROM = '2026-08-24T00:00:00+00:00';

	/**
	 * Overlap before the cursor.
	 */
	public const OVERLAP = 'PT1M';

	/**
	 * The moment a read starts from: the cursor minus the overlap.
	 *
	 * @param string|null $cursor The stored cursor, or null before the first run.
	 *
	 * @return DateTimeImmutable The start.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function start(string|null $cursor): DateTimeImmutable {
		$moment = $this->parse(value: $cursor);
		if ($moment === null) {
			return new DateTimeImmutable(self::BACKFILL_FROM);
		}

		return $moment->sub(new DateInterval(self::OVERLAP));
	}//end start()

	/**
	 * The moment everything up to which an earlier complete read has seen: the cursor, or the end of the dump.
	 *
	 * @param string|null $cursor The stored cursor.
	 *
	 * @return DateTimeImmutable The moment.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function seenUntil(string|null $cursor): DateTimeImmutable {
		return ($this->parse(value: $cursor) ?? new DateTimeImmutable(self::BACKFILL_FROM));
	}//end seenUntil()

	/**
	 * The JQL of an incremental Jira read.
	 *
	 * JQL compares `updated` in the Jira account's time zone at minute precision, so
	 * the start is rendered in that zone.
	 *
	 * @param string|null  $cursor   The stored cursor.
	 * @param array{projects: list<string>, timeZone: string, retry?: list<string>} $scope Project keys to read (empty
	 *                                                              reads every project the account sees), the Jira account's
	 *                                                              time zone and issue ids to read again.
	 *
	 * @return string The JQL.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function jql(string|null $cursor, array $scope): string {
		$start  = $this->start(cursor: $cursor)->setTimezone(new DateTimeZone($scope['timeZone']));
		$clause = sprintf('updated >= "%s"', $start->format('Y/m/d H:i'));
		$keys   = array_values(array_filter($scope['projects'], static fn ($key): bool => preg_match('/^[A-Z][A-Z0-9_]*$/', (string)$key) === 1));
		if ($keys !== []) {
			$clause = sprintf('project in ("%s") AND %s', implode('", "', $keys), $clause);
		}

		return self::withRetry(clause: $clause, ids: (array)($scope['retry'] ?? [])) . ' ORDER BY updated ASC';
	}//end jql()

	/**
	 * Widen the clause with the issues whose write failed last pass, numeric ids only.
	 *
	 * @param string            $clause The incremental clause.
	 * @param array<int, mixed> $ids    Issue ids to read again.
	 *
	 * @return string The clause.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	private static function withRetry(string $clause, array $ids): string {
		$ids = array_values(array_filter(array_map('strval', $ids), 'ctype_digit'));
		if ($ids === []) {
			return $clause;
		}

		return sprintf('(%s) OR id in (%s)', $clause, implode(', ', $ids));
	}//end withRetry()

	/**
	 * The `updatedFrom` of an incremental Tempo read, in UTC.
	 *
	 * @param string|null $cursor The stored cursor.
	 *
	 * @return string `yyyy-MM-ddTHH:mm:ssZ`.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function tempoFrom(string|null $cursor): string {
		return $this->start(cursor: $cursor)->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
	}//end tempoFrom()

	/**
	 * The later of two moments, as the cursor after a page.
	 *
	 * @param string|null $current   The latest moment so far.
	 * @param mixed       $candidate An object's `updated` value.
	 *
	 * @return string|null The later one, normalised to ISO 8601.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function later(string|null $current, mixed $candidate): string|null {
		if (is_string($candidate) === false) {
			return $current;
		}

		$next = $this->parse(value: $candidate);
		if ($next === null || $this->notBefore(current: $current, next: $next) === true) {
			return $current;
		}

		return $next->format(DATE_ATOM);
	}//end later()

	/**
	 * Whether the latest moment so far is at or after a candidate.
	 *
	 * @param string|null       $current The latest moment so far.
	 * @param DateTimeImmutable $next    The candidate.
	 *
	 * @return bool True when the candidate does not move the cursor.
	 */
	private function notBefore(string|null $current, DateTimeImmutable $next): bool {
		$now = $this->parse(value: $current);

		return $now !== null && $now >= $next;
	}//end notBefore()

	/**
	 * Parse a moment, or null when it is absent or unreadable.
	 *
	 * @param string|null $value The moment.
	 *
	 * @return DateTimeImmutable|null The parsed moment.
	 */
	private function parse(string|null $value): DateTimeImmutable|null {
		if (trim((string) $value) === '') {
			return null;
		}

		try {
			return new DateTimeImmutable($value);
		} catch (Exception) {
			return null;
		}
	}//end parse()
}//end class
