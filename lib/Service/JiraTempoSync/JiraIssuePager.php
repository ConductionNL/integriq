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
	/**
	 * The error of a read that stopped at the page cap.
	 */
	public const CAPPED = 'The page cap was reached; the next run continues.';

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
	 * @param string                                                          $jql     The JQL, ordered by `updated` ascending.
	 * @param array{fields?: list<string>, cursor?: string|null, expand?: string} $options The fields to read (`*all` when empty),
	 *                                                                                  the stored cursor (kept when nothing newer is
	 *                                                                                  read) and what Jira expands on every issue
	 *                                                                                  (`changelog` for the status history).
	 *
	 * @return PagedRead The read.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function fetch(string $jql, array $options=[]): PagedRead {
		return $this->pages(query: $this->query(jql: $jql, options: $options), cursor: ($options['cursor'] ?? null));
	}//end fetch()

	/**
	 * Read page after page while Jira hands a next-page token.
	 *
	 * @param array<string, int|string> $query  The search query of every page.
	 * @param string|null               $cursor The stored cursor, kept when nothing newer is read.
	 *
	 * @return PagedRead The read.
	 */
	private function pages(array $query, string|null $cursor): PagedRead {
		[$items, $token] = [[], null];
		for ($calls = 1; $calls <= $this->maxPages; $calls++) {
			$answer = $this->reader->get(slug: self::SOURCE, request: self::pageRequest(query: $query, token: $token));
			if ($answer['error'] !== '') {
				return new PagedRead(items: $items, complete: false, cursor: $cursor, calls: $calls, retryAfter: $answer['retryAfter'], error: $answer['error']);
			}

			array_push($items, ...self::issues(body: $answer['body']));
			$token = self::nextToken(body: $answer['body']);
			if ($token === null) {
				return new PagedRead(items: $items, complete: true, cursor: self::latest(items: $items, cursor: $cursor), calls: $calls);
			}
		}

		return new PagedRead(items: $items, complete: false, cursor: $cursor, calls: $this->maxPages, error: self::CAPPED);
	}//end pages()

	/**
	 * The search request of one page: the query, plus the page token after the first page.
	 *
	 * @param array<string, mixed> $query The search query.
	 * @param string|null          $token The next page token, null for the first page.
	 *
	 * @return array<string, mixed> The request.
	 */
	private static function pageRequest(array $query, string|null $token): array {
		return ['endpoint' => self::ENDPOINT, 'query' => ($query + array_filter(['nextPageToken' => $token]))];
	}//end pageRequest()

	/**
	 * The search query of every page.
	 *
	 * @param string                                       $jql     The JQL.
	 * @param array{fields?: list<string>, expand?: string} $options The fields and the expansion.
	 *
	 * @return array<string, int|string> The query.
	 */
	private function query(string $jql, array $options): array {
		$fields = ($options['fields'] ?? []);
		$query  = ['jql' => $jql, 'maxResults' => self::PAGE_SIZE, 'fields' => '*all'];
		if ($fields !== []) {
			$query['fields'] = implode(',', $fields);
		}

		$expand = (string) ($options['expand'] ?? '');
		if ($expand !== '') {
			$query['expand'] = $expand;
		}

		return $query;
	}//end query()

	/**
	 * The issues of one page.
	 *
	 * @param array<string, mixed> $body The page.
	 *
	 * @return list<array<string, mixed>> The issues.
	 */
	private static function issues(array $body): array {
		return array_values(array_filter((array)($body['issues'] ?? []), 'is_array'));
	}//end issues()

	/**
	 * The token of the next page, or null on the last page.
	 *
	 * @param array<string, mixed> $body The page.
	 *
	 * @return string|null The token.
	 */
	private static function nextToken(array $body): string|null {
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
	private static function latest(array $items, string|null $cursor): string|null {
		foreach ($items as $issue) {
			$cursor = (new SyncCursor())->later(current: $cursor, candidate: ($issue['fields']['updated'] ?? null));
		}

		return $cursor;
	}//end latest()
}//end class
