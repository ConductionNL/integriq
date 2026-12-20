<?php

/**
 * Reads the Jira issues changed since a cursor.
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
 * Pages `/rest/api/3/search/jql` with `nextPageToken` (`/search` answers 410).
 *
 * The JQL comes from {@see (new SyncCursor())->jql()}. An expired token answers a search
 * with an empty page, not 401, so a run probes the source before it trusts an
 * empty read (design D2); that probe is not this class's job.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class JiraIssuePager {
	/**
	 * The source slug.
	 */
	public const SOURCE = 'jira-cloud';

	/**
	 * The search endpoint.
	 */
	public const ENDPOINT = '/rest/api/3/search/jql';

	/**
	 * Issues per page (Jira's maximum for search/jql).
	 */
	public const PAGE_SIZE = 100;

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
	 * Read every issue the JQL selects.
	 *
	 * @param string       $jql    The JQL, ordered by `updated` ascending.
	 * @param list<string> $fields The fields to read; `*all` when empty.
	 * @param string|null  $cursor The stored cursor, kept when nothing newer is read.
	 * @param string       $expand What Jira expands on every issue (`changelog` for the status history), or ''.
	 *
	 * @return PagedRead The read.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function fetch(string $jql, array $fields, ?string $cursor, string $expand=''): PagedRead {
		$items = [];
		$token = null;
		$calls = 0;
		$wants = '*all';
		if ($fields !== []) {
			$wants = implode(',', $fields);
		}

		$query = ['jql' => $jql, 'maxResults' => self::PAGE_SIZE, 'fields' => $wants];
		if ($expand !== '') {
			$query['expand'] = $expand;
		}

		while ($calls < $this->maxPages) {
			$page = $query;
			if ($token !== null) {
				$page['nextPageToken'] = $token;
			}

			$answer = $this->reader->get(slug: self::SOURCE, endpoint: self::ENDPOINT, query: $page);
			$calls++;
			if ($answer['error'] !== '') {
				return new PagedRead(items: $items, complete: false, cursor: $cursor, calls: $calls, retryAfter: $answer['retryAfter'], error: $answer['error']);
			}

			foreach ((array)($answer['body']['issues'] ?? []) as $issue) {
				if (is_array($issue) === true) {
					$items[] = $issue;
				}
			}

			$token = self::nextToken(body: $answer['body']);
			if ($token === null) {
				return new PagedRead(items: $items, complete: true, cursor: self::latest(items: $items, cursor: $cursor), calls: $calls);
			}
		}//end while

		return new PagedRead(items: $items, complete: false, cursor: $cursor, calls: $calls, error: 'The page cap was reached; the next run continues.');
	}//end fetch()

	/**
	 * The token of the next page, or null on the last page.
	 *
	 * @param array<string, mixed> $body The page.
	 *
	 * @return string|null The token.
	 */
	private static function nextToken(array $body): ?string {
		$token = ($body['nextPageToken'] ?? null);
		if (($body['isLast'] ?? false) === true || is_string($token) === false || $token === '') {
			return null;
		}

		return $token;
	}//end nextToken()

	/**
	 * The latest `fields.updated` of the issues read.
	 *
	 * @param list<array<string, mixed>> $items  The issues.
	 * @param string|null                $cursor The stored cursor.
	 *
	 * @return string|null The new cursor.
	 */
	private static function latest(array $items, ?string $cursor): ?string {
		foreach ($items as $issue) {
			$cursor = (new SyncCursor())->later(current: $cursor, candidate: ($issue['fields']['updated'] ?? null));
		}

		return $cursor;
	}//end latest()
}//end class
