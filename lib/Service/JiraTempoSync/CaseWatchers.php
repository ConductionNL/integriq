<?php

/**
 * Jira watchers follow the synced case.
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

use Throwable;

/**
 * Makes the Jira watchers of an issue follow its case, as the importer's
 * `case_watchers` does: only watchers whose Atlassian account is in the user
 * map, in Jira's order, each once. A watcher without a Nextcloud account (an
 * ex-colleague, a client) follows nothing.
 *
 * The watcher list is read from `/rest/api/3/issue/{id}/watchers` only when the
 * issue's `watches.watchCount` is above zero (the search returns it with every
 * issue; an issue without it has nobody to follow, like the importer's archived ones). The sync only adds follows: a
 * follow can also be a Nextcloud user's own choice, so a watcher who stops
 * watching in Jira keeps following the case.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
 */
final class CaseWatchers {
	/**
	 * Constructor.
	 *
	 * @param SourceReader          $reader  Reads Jira.
	 * @param FollowSink            $follows Makes users follow a case.
	 * @param array<string, string> $userMap Atlassian account id => Nextcloud user id.
	 * @param bool                  $dryRun  Count only.
	 */
	public function __construct(
		private readonly SourceReader $reader,
		private readonly FollowSink $follows,
		private readonly array $userMap,
		private readonly bool $dryRun,
	) {
	}//end __construct()

	/**
	 * Make the issue's watchers follow its case.
	 *
	 * @param array<string, mixed>                               $issue The Jira issue, as the search returned it.
	 * @param array{register: string, schema: string, id: string} $case  The case.
	 *
	 * @return array{followed: int, present: int, refused: int, failed: int} Counts.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
	 */
	public function sync(array $issue, array $case): array {
		$counts = ['followed' => 0, 'present' => 0, 'refused' => 0, 'failed' => 0];
		$users  = $this->users(issue: $issue);
		if ($users === null) {
			$counts['failed'] = 1;
			return $counts;
		}

		foreach ($users as $userId) {
			$counts[$this->followOne(case: $case, userId: $userId)]++;
		}

		return $counts;
	}//end sync()

	/**
	 * The Nextcloud users who watch the issue in Jira, in Jira's order, each once.
	 *
	 * @param array<string, mixed> $issue The issue.
	 *
	 * @return list<string>|null The users, or null when the watchers could not be read.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
	 */
	public function users(array $issue): array|null {
		if ((int) ($issue['fields']['watches']['watchCount'] ?? 0) === 0) {
			return [];
		}

		$answer = $this->reader->get(
			slug: JiraIssuePager::SOURCE,
			request: ['endpoint' => '/rest/api/3/issue/' . rawurlencode((string) ($issue['id'] ?? '')) . '/watchers', 'query' => []]
		);
		if ($answer['error'] !== '') {
			return null;
		}

		return $this->mapped(watchers: (array) ($answer['body']['watchers'] ?? []));
	}//end users()

	/**
	 * The mapped users of a watcher list, each once.
	 *
	 * @param array<mixed> $watchers Jira's watchers.
	 *
	 * @return list<string> The Nextcloud users.
	 */
	private function mapped(array $watchers): array {
		$users = [];
		foreach (array_filter($watchers, 'is_array') as $watcher) {
			$userId = ($this->userMap[(string) ($watcher['accountId'] ?? '')] ?? null);
			if ($userId !== null && in_array($userId, $users, true) === false) {
				$users[] = (string) $userId;
			}
		}

		return $users;
	}//end mapped()

	/**
	 * Make one user follow the case; in a dry run only look.
	 *
	 * @param array{register: string, schema: string, id: string} $case   The case.
	 * @param string                                             $userId The user.
	 *
	 * @return string `followed`, `present`, `refused` or `failed`.
	 */
	private function followOne(array $case, string $userId): string {
		try {
			if ($this->dryRun === false) {
				return $this->follows->follow(case: $case, userId: $userId);
			}

			if ($this->follows->follows(caseUuid: $case['id'], userId: $userId) === true) {
				return 'present';
			}

			return 'followed';
		} catch (Throwable) {
			return 'failed';
		}
	}//end followOne()
}//end class
