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
use JsonException;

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
	 * GitHub's REST API version header value.
	 */
	private const API_VERSION = '2022-11-28';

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
	 * The provider of an installation token, called once per request.
	 *
	 * @var callable(): string
	 */
	private $tokenProvider;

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
		private readonly ClientInterface $client,
		callable $tokenProvider,
		private readonly string $apiBase = 'https://api.github.com',
	) {
		$this->tokenProvider = $tokenProvider;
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
		$query = ['state' => 'open', 'sort' => 'updated', 'direction' => 'asc', 'per_page' => 100];
		if ($since !== null) {
			$query['state'] = 'all';
			$query['since'] = $since;
		}

		$url    = $this->repoUrl(repository: $repository).'/issues?'.http_build_query(data: $query);
		$issues = [];
		for ($page = 0; $page < self::MAX_PAGES && $url !== null; $page++) {
			[$rows, $url] = $this->getPage(url: $url);
			foreach ($rows as $row) {
				if (is_array(value: $row) === false || isset($row['pull_request']) === true) {
					continue;
				}

				$issues[] = $this->toIssue(repository: $repository, row: $row);
			}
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
		[$row] = $this->getPage(url: $this->repoUrl(repository: $repository).'/issues/'.$number);

		return $this->toIssue(repository: $repository, row: $row);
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

		try {
			$payload = json_decode(json: $body, associative: true, flags: JSON_THROW_ON_ERROR);
		} catch (JsonException $e) {
			throw new InvalidArgumentException(message: 'The delivery body is not JSON.', previous: $e);
		}

		if (is_array(value: $payload) === false) {
			throw new InvalidArgumentException(message: 'The delivery body is not an object.');
		}

		$repository = (string) ($payload['repository']['full_name'] ?? '');
		$issue      = null;
		if (is_array(value: $payload['issue'] ?? null) === true && $repository !== '') {
			$issue = $this->toIssue(repository: $repository, row: $payload['issue']);
		}

		$comment = null;
		$link    = null;
		if ($kind === 'comment' && is_array(value: $payload['comment'] ?? null) === true) {
			$comment = (string) ($payload['comment']['body'] ?? '');
			$link    = (string) ($payload['comment']['html_url'] ?? '');
		}

		return new TrackerEvent(
			deliveryId: (string) ($headers['x-github-delivery'] ?? ''),
			kind: $kind,
			action: (string) ($payload['action'] ?? ''),
			sender: (string) ($payload['sender']['login'] ?? ''),
			issue: $issue,
			comment: $comment,
			commentUrl: $link,
		);
	}//end parseEvent()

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

	/**
	 * GET one page and the URL of the next one.
	 *
	 * @param string $url The page URL.
	 *
	 * @return array{0: array<mixed>, 1: string|null} The decoded body and the next page's URL, or null.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	private function getPage(string $url): array {
		$response = $this->client->request(
			'GET',
			$url,
			[
				'headers' => [
					'Accept'               => 'application/vnd.github+json',
					'Authorization'        => 'Bearer '.($this->tokenProvider)(),
					'X-GitHub-Api-Version' => self::API_VERSION,
				],
			]
		);

		$decoded = json_decode(json: (string) $response->getBody(), associative: true, flags: JSON_THROW_ON_ERROR);
		$next    = null;
		$match   = [];
		if (preg_match(pattern: '/<([^>]+)>;\s*rel="next"/', subject: $response->getHeaderLine('Link'), matches: $match) === 1) {
			$next = $this->onApiOrigin(url: $match[1]);
		}

		if (is_array(value: $decoded) === false) {
			$decoded = [];
		}

		return [$decoded, $next];
	}//end getPage()

	/**
	 * A next-page URL only when it stays on the API's own origin, so a tampered `Link` header
	 * cannot send the installation token to another host.
	 *
	 * @param string $url The URL from the `Link` header.
	 *
	 * @return string|null The URL, or null when it leaves the API origin.
	 *
	 * @psalm-taint-escape ssrf
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-authenticates-as-a-github-app-installation-within-a-request-budget-req-its-002
	 */
	private function onApiOrigin(string $url): ?string {
		$api  = parse_url(url: $this->apiBase);
		$page = parse_url(url: $url);
		if (is_array(value: $api) === false || is_array(value: $page) === false) {
			return null;
		}

		$same = ($page['scheme'] ?? '') === 'https'
			&& strtolower(string: $page['scheme'] ?? '') === strtolower(string: $api['scheme'] ?? '')
			&& strtolower(string: $page['host'] ?? '') === strtolower(string: $api['host'] ?? '')
			&& ($page['port'] ?? null) === ($api['port'] ?? null)
			&& isset($page['user']) === false;
		if ($same === false) {
			return null;
		}

		return $url;
	}//end onApiOrigin()

	/**
	 * One GitHub issue object as a tracker issue.
	 *
	 * @param string       $repository The repository, owner/name.
	 * @param array<mixed> $row        GitHub's issue object.
	 *
	 * @return TrackerIssue The issue.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function toIssue(string $repository, array $row): TrackerIssue {
		$labels = [];
		foreach ((array) ($row['labels'] ?? []) as $label) {
			if (is_array(value: $label) === true) {
				$label = $label['name'] ?? '';
			}

			$labels[] = (string) $label;
		}

		$assignees = [];
		foreach ((array) ($row['assignees'] ?? []) as $assignee) {
			$assignees[] = (string) ($assignee['login'] ?? '');
		}

		$milestone = null;
		if (is_array(value: $row['milestone'] ?? null) === true) {
			$milestone = (string) ($row['milestone']['title'] ?? '');
		}

		$reason = null;
		if (isset($row['state_reason']) === true) {
			$reason = (string) $row['state_reason'];
		}

		return new TrackerIssue(
			repository: $repository,
			number: (int) ($row['number'] ?? 0),
			url: (string) ($row['html_url'] ?? ''),
			title: (string) ($row['title'] ?? ''),
			body: (string) ($row['body'] ?? ''),
			state: (string) ($row['state'] ?? 'open'),
			stateReason: $reason,
			labels: array_values(array: array_filter(array: $labels, callback: static fn (string $name): bool => $name !== '')),
			assignees: array_values(array: array_filter(array: $assignees, callback: static fn (string $login): bool => $login !== '')),
			milestone: $milestone,
			updatedAt: (string) ($row['updated_at'] ?? ''),
		);
	}//end toIssue()
}//end class
