<?php

/**
 * Turns GitHub push and pull request deliveries into code-activity events.
 *
 * @category Service
 * @package  OCA\Integriq\Service\CodeActivity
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

namespace OCA\Integriq\Service\CodeActivity;

use Closure;

/**
 * Maps a delivery to one event per commit or pull request action, for its
 * mapped Nextcloud user only.
 *
 * The author is mapped through the issue sync's `userMap`, passed in as a
 * lookup. An author with no mapping yields no event at all: nobody else's
 * timeline may receive it, and a guess would put work on the wrong person.
 *
 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-a-mapped-author-s-commits-and-pull-requests-become-events
 */
final class CodeActivityEventMapper {

	public const KIND_COMMIT = 'commit';

	public const KIND_PR_OPENED = 'pr-opened';

	public const KIND_PR_UPDATED = 'pr-updated';

	public const KIND_PR_REVIEWED = 'pr-reviewed';

	public const KIND_PR_MERGED = 'pr-merged';

	/**
	 * The pull request actions that count as an update.
	 *
	 * @var list<string>
	 */
	private const UPDATE_ACTIONS = ['synchronize', 'edited', 'reopened', 'ready_for_review'];

	/**
	 * Constructor.
	 *
	 * @param Closure(string): ?string $userFor The Nextcloud user for a GitHub login or e-mail, or null.
	 */
	public function __construct(
		private readonly Closure $userFor,
	) {
	}//end __construct()

	/**
	 * The events of one delivery.
	 *
	 * @param string               $event   The X-GitHub-Event header.
	 * @param array<string, mixed> $payload The decoded body.
	 *
	 * @return list<array<string, mixed>> Events with userId, occurredAt, kind, repository, title, url and issueKeys.
	 *
	 * @spec openspec/changes/github-code-activity/specs/code-activity/spec.md#requirement-a-mapped-author-s-commits-and-pull-requests-become-events
	 */
	public function events(string $event, array $payload): array {
		$repository = (string) ($payload['repository']['full_name'] ?? '');
		if ($repository === '') {
			return [];
		}

		return match ($event) {
			'push' => $this->pushEvents(payload: $payload, repository: $repository),
			'pull_request' => $this->pullRequestEvents(payload: $payload, repository: $repository),
			'pull_request_review' => $this->reviewEvents(payload: $payload, repository: $repository),
			default => [],
		};
	}//end events()

	/**
	 * One event per commit of a push, for the commit's own author.
	 *
	 * @param array<string, mixed> $payload    The push payload.
	 * @param string               $repository The `owner/name`.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function pushEvents(array $payload, string $repository): array {
		$events = [];
		foreach ((array) ($payload['commits'] ?? []) as $commit) {
			if (is_array($commit) === false || ($commit['distinct'] ?? true) === false) {
				continue;
			}

			$author = (array) ($commit['author'] ?? []);
			$userId = $this->userOf(logins: [(string) ($author['username'] ?? ''), (string) ($author['email'] ?? '')]);
			if ($userId === null) {
				continue;
			}

			$message  = (string) ($commit['message'] ?? '');
			$subject  = explode("\n", $message, 2)[0];
			$events[] = $this->event(
				userId: $userId,
				kind: self::KIND_COMMIT,
				facts: [
					'occurredAt' => (string) ($commit['timestamp'] ?? ''),
					'repository' => $repository,
					'title'      => trim($subject),
					'url'        => (string) ($commit['url'] ?? ''),
				],
				text: $message
			);
		}//end foreach

		return $events;
	}//end pushEvents()

	/**
	 * The event of a pull request action, for the person who acted.
	 *
	 * @param array<string, mixed> $payload    The pull_request payload.
	 * @param string               $repository The `owner/name`.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function pullRequestEvents(array $payload, string $repository): array {
		$pr     = (array) ($payload['pull_request'] ?? []);
		$action = (string) ($payload['action'] ?? '');
		$kind   = match (true) {
			$action === 'opened' => self::KIND_PR_OPENED,
			in_array($action, self::UPDATE_ACTIONS, true) => self::KIND_PR_UPDATED,
			$action === 'closed' && ($pr['merged'] ?? false) === true => self::KIND_PR_MERGED,
			default => null,
		};
		if ($kind === null) {
			return [];
		}

		$userId = $this->userOf(logins: [(string) ($payload['sender']['login'] ?? '')]);
		if ($userId === null) {
			return [];
		}

		$time = (string) ($pr['updated_at'] ?? '');
		if ($kind === self::KIND_PR_MERGED && isset($pr['merged_at']) === true) {
			$time = (string) $pr['merged_at'];
		}

		return [$this->pullRequestEvent(userId: $userId, kind: $kind, pr: $pr, time: $time, repository: $repository)];
	}//end pullRequestEvents()

	/**
	 * The event of a submitted review, for the reviewer.
	 *
	 * @param array<string, mixed> $payload    The pull_request_review payload.
	 * @param string               $repository The `owner/name`.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function reviewEvents(array $payload, string $repository): array {
		if ((string) ($payload['action'] ?? '') !== 'submitted') {
			return [];
		}

		$review = (array) ($payload['review'] ?? []);
		$userId = $this->userOf(logins: [(string) ($review['user']['login'] ?? '')]);
		if ($userId === null) {
			return [];
		}

		$pr = (array) ($payload['pull_request'] ?? []);

		return [
			$this->pullRequestEvent(
				userId: $userId,
				kind: self::KIND_PR_REVIEWED,
				pr: $pr,
				time: (string) ($review['submitted_at'] ?? ''),
				repository: $repository
			),
		];
	}//end reviewEvents()

	/**
	 * A pull request event, its issue keys read from the title and body.
	 *
	 * @param string               $userId     The Nextcloud user.
	 * @param string               $kind       One of the pr- kinds.
	 * @param array<string, mixed> $pr         The pull request.
	 * @param string               $time       When it happened.
	 * @param string               $repository The `owner/name`.
	 *
	 * @return array<string, mixed>
	 */
	private function pullRequestEvent(string $userId, string $kind, array $pr, string $time, string $repository): array {
		$title = (string) ($pr['title'] ?? '');

		return $this->event(
			userId: $userId,
			kind: $kind,
			facts: [
				'occurredAt' => $time,
				'repository' => $repository,
				'title'      => $title,
				'url'        => (string) ($pr['html_url'] ?? ''),
			],
			text: $title."\n".(string) ($pr['body'] ?? '')
		);
	}//end pullRequestEvent()

	/**
	 * The event shape every kind shares.
	 *
	 * @param string                $userId The Nextcloud user.
	 * @param string                $kind   The kind.
	 * @param array<string, string> $facts  occurredAt, repository, title and url.
	 * @param string                $text   The text issue references are read from.
	 *
	 * @return array<string, mixed>
	 */
	private function event(string $userId, string $kind, array $facts, string $text): array {
		return [
			'userId'    => $userId,
			'kind'      => $kind,
			...$facts,
			'issueKeys' => IssueReferenceParser::keys(text: $text, repository: $facts['repository']),
		];
	}//end event()

	/**
	 * The first mapped Nextcloud user among the given logins or e-mails.
	 *
	 * @param list<string> $logins Candidate logins or e-mail addresses.
	 *
	 * @return string|null
	 */
	private function userOf(array $logins): ?string {
		foreach ($logins as $login) {
			if (trim($login) === '') {
				continue;
			}

			$userId = ($this->userFor)(trim($login));
			if ($userId !== null && $userId !== '') {
				return $userId;
			}
		}

		return null;
	}//end userOf()
}//end class
