<?php

/**
 * The GitHub adapter of the issue-tracker sync: reads issues over GitHub's REST API and parses its webhooks.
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

use GuzzleHttp\ClientInterface;
use InvalidArgumentException;

/**
 * Design D1 of issue-tracker-sync, first adapter. Endpoints: `GET /repos/{owner}/{repo}/issues`
 * (state=all, sort=updated, direction=asc, since, per_page=100, paged by the `Link` header) and
 * `GET /repos/{owner}/{repo}/issues/{n}`. Pull requests share the issues list and are skipped.
 * The installation token comes from a provider per call and is never kept (REQ-ITS-002).
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
 */
final class GitHubIssueAdapter implements IssueTrackerAdapter {
	/**
	 * The most pages one listing reads; a backfill beyond it continues on the next run.
	 */
	private const MAX_PAGES = 50;

	/**
	 * The webhook events the sync handles, mapped to the event kind.
	 */
	private const KINDS = [
		'issues'        => 'issue',
		'issue_comment' => 'comment',
		'label'         => 'label',
	];

	/**
	 * Reads API pages with the installation token.
	 *
	 * @var GitHubApiPager
	 */
	private readonly GitHubApiPager $pager;

	/**
	 * Maps GitHub payloads onto tracker issues and events.
	 *
	 * @var GitHubIssueMapper
	 */
	private readonly GitHubIssueMapper $mapper;

	/**
	 * Constructor.
	 *
	 * @param ClientInterface    $client        The HTTP client.
	 * @param callable(): string $tokenProvider Returns a GitHub App installation token.
	 * @param string             $apiBase       The API root, https://api.github.com unless GitHub Enterprise.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	public function __construct(
		ClientInterface $client,
		callable $tokenProvider,
		private readonly string $apiBase = 'https://api.github.com',
	) {
		$this->pager  = new GitHubApiPager(client: $client, tokenProvider: $tokenProvider, apiBase: $apiBase);
		$this->mapper = new GitHubIssueMapper();
	}//end __construct()

	/**
	 * The issues of one repository changed at or after a time, oldest first.
	 *
	 * @param string      $repository The repository, owner/name.
	 * @param string|null $since      ISO 8601 UTC, or null for every open issue (the first backfill).
	 *
	 * @return list<TrackerIssue> The changed issues.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function listChangedSince(string $repository, ?string $since): array {
		$url    = $this->repoUrl(repository: $repository).'/issues?'.http_build_query(data: $this->listQuery(since: $since));
		$issues = [];
		for ($page = 0; $page < self::MAX_PAGES && $url !== null; $page++) {
			[$rows, $url] = $this->pager->getPage(url: $url);
			$issues       = array_merge($issues, $this->issuesFrom(repository: $repository, rows: $rows));
		}

		return $issues;
	}//end listChangedSince()

	/**
	 * One issue.
	 *
	 * @param string $repository The repository, owner/name.
	 * @param int    $number     The issue number.
	 *
	 * @return TrackerIssue The issue.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function get(string $repository, int $number): TrackerIssue {
		[$row] = $this->pager->getPage(url: $this->repoUrl(repository: $repository).'/issues/'.$number);

		return $this->mapper->toIssue(repository: $repository, row: $row);
	}//end get()

	/**
	 * Parse a webhook delivery the caller has already verified (REQ-WHS-003).
	 *
	 * @param array<string, string> $headers The delivery's headers, names in any case.
	 * @param string                $body    The raw body.
	 *
	 * @return TrackerEvent|null The event, or null for an event type the sync does not handle.
	 *
	 * @throws InvalidArgumentException When the body is not a GitHub event object.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function parseEvent(array $headers, string $body): ?TrackerEvent {
		$headers = array_change_key_case(array: $headers, case: CASE_LOWER);
		$kind    = self::KINDS[$headers['x-github-event'] ?? ''] ?? null;
		if ($kind === null) {
			return null;
		}

		return $this->mapper->event(headers: $headers, kind: $kind, payload: $this->mapper->decode(body: $body));
	}//end parseEvent()

	/**
	 * The list query: open issues for the first backfill, else every issue changed since a time.
	 *
	 * @param string|null $since ISO 8601 UTC, or null.
	 *
	 * @return array<string, int|string> The query parameters.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	private function listQuery(?string $since): array {
		$query = ['state' => 'open', 'sort' => 'updated', 'direction' => 'asc', 'per_page' => 100];
		if ($since !== null) {
			$query['state'] = 'all';
			$query['since'] = $since;
		}

		return $query;
	}//end listQuery()

	/**
	 * The issues on one page, without pull requests.
	 *
	 * @param string       $repository The repository, owner/name.
	 * @param array<mixed> $rows       The page's rows.
	 *
	 * @return list<TrackerIssue> The issues.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	private function issuesFrom(string $repository, array $rows): array {
		$issues = [];
		foreach ($rows as $row) {
			if (is_array(value: $row) === true && isset($row['pull_request']) === false) {
				$issues[] = $this->mapper->toIssue(repository: $repository, row: $row);
			}
		}

		return $issues;
	}//end issuesFrom()

	/**
	 * The API URL of a repository.
	 *
	 * @param string $repository The repository, owner/name.
	 *
	 * @return string The URL.
	 *
	 * @throws InvalidArgumentException When the name is not owner/name, or a part is . or ..
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	private function repoUrl(string $repository): string {
		if (preg_match(pattern: '/^(?!\.{1,2}\/)[A-Za-z0-9_.-]+\/(?!\.{1,2}$)[A-Za-z0-9_.-]+$/', subject: $repository) !== 1) {
			throw new InvalidArgumentException(message: 'A repository is named owner/name.');
		}

		return rtrim(string: $this->apiBase, characters: '/').'/repos/'.$repository;
	}//end repoUrl()

}//end class
