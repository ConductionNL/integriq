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
 * The one minute of read overlap therefore posts nothing twice. Edits of an older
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
	 * @param array<string, mixed>  $issue    The Jira issue, as the search returned it.
	 * @param string                $caseUuid Its case.
	 * @param DateTimeImmutable     $after    Comments created after this moment are new.
	 * @param array<string, string> $userMap  Atlassian account id => Nextcloud user id.
	 * @param bool                  $dryRun   Count only.
	 *
	 * @return array{posted: int, failed: int} Counts.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function sync(array $issue, string $caseUuid, DateTimeImmutable $after, array $userMap, bool $dryRun): array {
		$counts   = ['posted' => 0, 'failed' => 0];
		$comments = $this->comments(issue: $issue);
		if ($comments === null) {
			return ['posted' => 0, 'failed' => 1];
		}

		foreach ($comments as $comment) {
			if (self::createdAfter(comment: $comment, after: $after) === false) {
				continue;
			}

			$note = (new JiraIssueCaseMapper())->noteFor(comment: $comment, caseUuid: $caseUuid, userMap: $userMap);
			try {
				if ($dryRun === false) {
					$this->sink->post(caseUuid: $caseUuid, message: (string)$note['message'], userId: $note['author']);
				}

				$counts['posted']++;
			} catch (Throwable) {
				$counts['failed']++;
			}
		}

		return $counts;
	}//end sync()

	/**
	 * Every comment of the issue.
	 *
	 * @param array<string, mixed> $issue The issue.
	 *
	 * @return list<array<string, mixed>>|null The comments, or null when they could not all be read.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function comments(array $issue): ?array {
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
	private function paged(string $issueId): ?array {
		$comments = [];
		$read     = 0;
		do {
			$answer = $this->reader->get(
				slug: JiraIssuePager::SOURCE,
				endpoint: '/rest/api/3/issue/' . rawurlencode($issueId) . '/comment',
				query: ['startAt' => $read, 'maxResults' => self::PAGE_SIZE, 'orderBy' => 'created']
			);
			if ($answer['error'] !== '') {
				return null;
			}

			$page = array_values(array_filter((array)($answer['body']['comments'] ?? []), 'is_array'));
			array_push($comments, ...$page);
			$read += count($page);
			$total = (int)($answer['body']['total'] ?? 0);
		} while ($page !== [] && $read < $total);

		return $comments;
	}//end paged()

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
