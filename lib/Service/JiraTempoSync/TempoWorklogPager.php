<?php

/**
 * Reads the Tempo worklogs changed since a cursor.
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

/**
 * Pages Tempo `/worklogs?updatedFrom=` by offset until `metadata.next` is gone.
 *
 * Worklogs and leave both come from this read: leave is a worklog on a leave
 * account ({@see TempoLeaveMapper::LEAVE_ACCOUNTS}), split out by the run.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class TempoWorklogPager {
	/**
	 * The source slug.
	 */
	public const SOURCE = 'tempo-cloud';

	/**
	 * The worklog endpoint, relative to the source's `https://api.tempo.io/4`.
	 */
	public const ENDPOINT = '/worklogs';

	/**
	 * Worklogs per page.
	 */
	public const PAGE_SIZE = 1000;

	/**
	 * Constructor.
	 *
	 * @param SourceReader $reader   Reads the source.
	 * @param int          $maxPages Pages per run; a longer read continues next run.
	 */
	public function __construct(
		private readonly SourceReader $reader,
		private readonly int $maxPages=200,
	) {
	}//end __construct()

	/**
	 * Read every worklog updated since the cursor (minus the overlap).
	 *
	 * @param string|null $cursor The stored cursor.
	 *
	 * @return PagedRead The read.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function fetch(string|null $cursor): PagedRead {
		$query = ['updatedFrom' => (new SyncCursor())->tempoFrom(cursor: $cursor)];

		return $this->pages(request: ['endpoint' => self::ENDPOINT, 'query' => $query, 'cursor' => $cursor]);
	}//end fetch()

	/**
	 * Read every worklog Tempo holds up to today, for the reconcile.
	 *
	 * @param string $today The last day to read (Y-m-d).
	 *
	 * @return PagedRead The read; its cursor is unused.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function fetchAll(string $today): PagedRead {
		return $this->pages(request: ['endpoint' => self::ENDPOINT, 'query' => ['from' => '1970-01-01', 'to' => $today], 'cursor' => null]);
	}//end fetchAll()

	/**
	 * Read every worklog of one person in one calendar year, for leave (REQ-JTS-006).
	 *
	 * @param string $accountId The Atlassian account id.
	 * @param int    $year      The year.
	 *
	 * @return PagedRead The read; its cursor is unused.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-leave-becomes-humaniq-leave-requests-req-jts-006
	 */
	public function fetchUserYear(string $accountId, int $year): PagedRead {
		$query = ['from' => sprintf('%04d-01-01', $year), 'to' => sprintf('%04d-12-31', $year)];

		return $this->pages(request: ['endpoint' => self::ENDPOINT . '/user/' . rawurlencode($accountId), 'query' => $query, 'cursor' => null]);
	}//end fetchUserYear()

	/**
	 * Page an endpoint by offset while `metadata.next` is set.
	 *
	 * @param array{endpoint: string, query: array<string, mixed>, cursor: string|null} $request The endpoint, the selection and the stored cursor.
	 *
	 * @return PagedRead The read.
	 */
	private function pages(array $request): PagedRead {
		[$items, $cursor] = [[], $request['cursor']];
		for ($calls = 1; $calls <= $this->maxPages; $calls++) {
			$query  = $request['query'] + ['limit' => self::PAGE_SIZE, 'offset' => count($items)];
			$answer = $this->reader->get(slug: self::SOURCE, request: ['endpoint' => $request['endpoint'], 'query' => $query]);
			if ($answer['error'] !== '') {
				return new PagedRead(items: $items, complete: false, cursor: $cursor, calls: $calls, retryAfter: $answer['retryAfter'], error: $answer['error']);
			}

			array_push($items, ...self::results(body: $answer['body']));
			if (self::last(body: $answer['body']) === true) {
				return new PagedRead(items: $items, complete: true, cursor: self::latest(items: $items, cursor: $cursor), calls: $calls);
			}
		}

		return new PagedRead(items: $items, complete: false, cursor: $cursor, calls: $this->maxPages, error: JiraIssuePager::CAPPED);
	}//end pages()

	/**
	 * The worklogs of one page.
	 *
	 * @param array<string, mixed> $body The page.
	 *
	 * @return list<array<string, mixed>> The worklogs.
	 */
	private static function results(array $body): array {
		return array_values(array_filter((array)($body['results'] ?? []), 'is_array'));
	}//end results()

	/**
	 * Whether a page is the last: no next link, or nothing on it.
	 *
	 * @param array<string, mixed> $body The page.
	 *
	 * @return bool True on the last page.
	 */
	private static function last(array $body): bool {
		$next = ($body['metadata']['next'] ?? null);

		return is_string($next) === false || $next === '' || self::results(body: $body) === [];
	}//end last()

	/**
	 * The latest `updatedAt` of the worklogs read.
	 *
	 * @param list<array<string, mixed>> $items  The worklogs.
	 * @param string|null                $cursor The stored cursor.
	 *
	 * @return string|null The new cursor.
	 */
	private static function latest(array $items, string|null $cursor): string|null {
		foreach ($items as $worklog) {
			$cursor = (new SyncCursor())->later(current: $cursor, candidate: ($worklog['updatedAt'] ?? null));
		}

		return $cursor;
	}//end latest()
}//end class
