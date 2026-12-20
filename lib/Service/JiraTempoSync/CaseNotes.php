<?php

/**
 * Syncs the new Jira comments of an issue as notes on its case.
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

use DateTimeImmutable;
use Exception;
use Throwable;

/**
 * Posts the comments created after the previous complete read as notes.
 *
 * A comment updates its issue's `updated`, so a comment created at or before the
 * stored cursor was read, and posted, by an earlier complete run. Only comments
 * created after it are posted; without a cursor, those after the end of the dump.
 * The one minute of read overlap therefore posts nothing twice. A comment over
 * the 1,000-character cap is posted as numbered parts (`CommentParts`), as the
 * historical load wrote it. Edits of an older
 * comment are not carried over: the importer did not carry them either.
 *
 * The search's embedded `comment` field holds the first page; an issue with more
 * comments than that is read from `/rest/api/3/issue/{id}/comment`.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
 */
final class CaseNotes {
	/**
	 * Comments per page of the comment endpoint.
	 */
	public const PAGE_SIZE = 100;

	/**
	 * Where the current call posts: caseUuid, after, userMap and dryRun.
	 *
	 * @var array<string, mixed>
	 */
	private array $target = [];

	/**
	 * Constructor.
	 *
	 * @param SourceReader $reader Reads Jira.
	 * @param NoteSink     $sink   Posts notes.
	 */
	public function __construct(
		private readonly SourceReader $reader,
		private readonly NoteSink $sink,
	) {
	}//end __construct()

	/**
	 * Post the issue's new comments on its case.
	 *
	 * @param array<string, mixed> $issue  The Jira issue, as the search returned it.
	 * @param array<string, mixed> $target `caseUuid` (its case), `after` (a DateTimeImmutable: comments
	 *                                     created after it are new), `userMap` (Atlassian account id =>
	 *                                     Nextcloud user id) and `dryRun` (count only).
	 *
	 * @return array{posted: int, failed: int} Counts.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function sync(array $issue, array $target): array {
		$this->target = $target;
		$comments     = $this->comments(issue: $issue);
		if ($comments === null) {
			return ['posted' => 0, 'failed' => 1];
		}

		$new = array_filter($comments, static fn (array $comment): bool => self::createdAfter(comment: $comment, after: $target['after']));

		return $this->postAll(parts: $this->parts(comments: $new));
	}//end sync()

	/**
	 * Post every comment of the issue that has no note on the case yet.
	 *
	 * Used where no cursor says which comments are new (a webhook delivery):
	 * the key is the note's message, counted, so a comment already posted is
	 * never posted again and two equal comments still give two notes.
	 *
	 * @param array<string,mixed> $issue  The issue as the search returned it.
	 * @param array<string,mixed> $target `caseUuid`, `userMap` and `dryRun`, as for sync().
	 *
	 * @return array{posted: int, failed: int} Counts.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-deliveries-only-name-what-changed-req-jts-010
	 */
	public function syncMissing(array $issue, array $target): array {
		$this->target = $target;
		$comments     = $this->comments(issue: $issue);
		$present      = $this->sink->messages(caseUuid: (string)$target['caseUuid']);
		if ($comments === null || $present === null) {
			return ['posted' => 0, 'failed' => 1];
		}

		return $this->postAll(parts: self::missing(parts: $this->parts(comments: $comments), present: $present));
	}//end syncMissing()

	/**
	 * The notes of comments, each split into its numbered parts.
	 *
	 * @param array<array<string, mixed>> $comments The Jira comments.
	 *
	 * @return list<array<string, mixed>> The note parts, in order.
	 */
	private function parts(array $comments): array {
		$mapper = new JiraIssueCaseMapper(userMap: (array)($this->target['userMap'] ?? []));
		$parts  = [];
		foreach ($comments as $comment) {
			$note = $mapper->noteFor(comment: $comment, caseUuid: (string)$this->target['caseUuid']);
			array_push($parts, ...array_values((new CommentParts())->split(note: $note)));
		}

		return $parts;
	}//end parts()

	/**
	 * The parts whose message is not on the case yet; each present message covers one equal part.
	 *
	 * @param list<array<string, mixed>> $parts   The note parts.
	 * @param array<int, string>         $present The messages already on the case.
	 *
	 * @return list<array<string, mixed>> The parts to post.
	 */
	private static function missing(array $parts, array $present): array {
		$have    = array_count_values($present);
		$missing = [];
		foreach ($parts as $part) {
			$message = (string)$part['message'];
			if (($have[$message] ?? 0) > 0) {
				$have[$message]--;
				continue;
			}

			$missing[] = $part;
		}

		return $missing;
	}//end missing()

	/**
	 * Post note parts and count the outcomes.
	 *
	 * @param list<array<string, mixed>> $parts The note parts.
	 *
	 * @return array{posted: int, failed: int} Counts.
	 */
	private function postAll(array $parts): array {
		$counts = ['posted' => 0, 'failed' => 0];
		foreach ($parts as $part) {
			$counts[$this->post(note: $part)]++;
		}

		return $counts;
	}//end postAll()

	/**
	 * Post one note (a comment, or one numbered part of a long one); in a dry run only count it.
	 *
	 * @param array<string, mixed> $note The note.
	 *
	 * @return string `posted` or `failed`.
	 */
	private function post(array $note): string {
		try {
			if (($this->target['dryRun'] ?? true) === false) {
				$this->sink->post(caseUuid: (string)$this->target['caseUuid'], note: ['message' => (string)$note['message'], 'author' => $note['author']]);
			}
		} catch (Throwable) {
			return 'failed';
		}

		return 'posted';
	}//end post()

	/**
	 * Every comment of the issue.
	 *
	 * @param array<string, mixed> $issue The issue.
	 *
	 * @return list<array<string, mixed>>|null The comments, or null when they could not all be read.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function comments(array $issue): array|null {
		$embedded = (array)($issue['fields']['comment'] ?? []);
		$comments = array_values(array_filter((array)($embedded['comments'] ?? []), 'is_array'));
		$total    = (int)($embedded['total'] ?? count($comments));
		if ($total <= count($comments) || isset($issue['id']) === false) {
			return $comments;
		}

		return $this->paged(issueId: (string)$issue['id']);
	}//end comments()

	/**
	 * Read every comment of an issue from the comment endpoint.
	 *
	 * @param string $issueId The issue id.
	 *
	 * @return list<array<string, mixed>>|null The comments, or null on a failed page.
	 */
	private function paged(string $issueId): array|null {
		$comments = [];
		do {
			$body = $this->page(issueId: $issueId, startAt: count($comments));
			if ($body === null) {
				return null;
			}

			$page = array_values(array_filter((array)($body['comments'] ?? []), 'is_array'));
			array_push($comments, ...$page);
			$more = ($page !== [] && count($comments) < (int)($body['total'] ?? 0));
		} while ($more === true);

		return $comments;
	}//end paged()

	/**
	 * One page of an issue's comments, oldest first.
	 *
	 * @param string $issueId The issue id.
	 * @param int    $startAt The comments already read.
	 *
	 * @return array<string, mixed>|null The page body, or null when the page could not be read.
	 */
	private function page(string $issueId, int $startAt): array|null {
		$answer = $this->reader->get(
			slug: JiraIssuePager::SOURCE,
			request: [
				'endpoint' => '/rest/api/3/issue/' . rawurlencode($issueId) . '/comment',
				'query'    => ['startAt' => $startAt, 'maxResults' => self::PAGE_SIZE, 'orderBy' => 'created'],
			]
		);
		if ($answer['error'] !== '') {
			return null;
		}

		return (array)$answer['body'];
	}//end page()

	/**
	 * Whether a comment was created after a moment.
	 *
	 * @param array<string, mixed> $comment The comment.
	 * @param DateTimeImmutable    $after   The moment.
	 *
	 * @return bool Created after it.
	 */
	private static function createdAfter(array $comment, DateTimeImmutable $after): bool {
		$created = ($comment['created'] ?? null);
		if (is_string($created) === false) {
			return false;
		}

		try {
			return new DateTimeImmutable($created) > $after;
		} catch (Exception) {
			return false;
		}
	}//end createdAfter()
}//end class
