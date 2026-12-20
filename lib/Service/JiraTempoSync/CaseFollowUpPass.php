<?php

/**
 * The follow-ups of one polled pass, with their counts.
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

/**
 * Posts the new comments of each written case and makes its watchers follow
 * it, and counts both for the run's log line.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
 */
final class CaseFollowUpPass {
	/**
	 * Notes posted and failed.
	 *
	 * @var array{posted: int, failed: int}
	 */
	private array $noteCounts = ['posted' => 0, 'failed' => 0];

	/**
	 * Follows stored, already present, refused and failed.
	 *
	 * @var array{followed: int, present: int, refused: int, failed: int}
	 */
	private array $followCounts = ['followed' => 0, 'present' => 0, 'refused' => 0, 'failed' => 0];

	/**
	 * Constructor.
	 *
	 * @param CaseNotes            $notes    Posts the new comments.
	 * @param CaseWatchers|null    $watchers Makes the watchers follow, or null when off.
	 * @param DateTimeImmutable|null $after Comments created after this moment are new; null for a webhook delivery.
	 * @param array<string, mixed> $settings The sync settings.
	 */
	public function __construct(
		private readonly CaseNotes $notes,
		private readonly CaseWatchers|null $watchers,
		private readonly DateTimeImmutable|null $after,
		private readonly array $settings,
	) {
	}//end __construct()

	/**
	 * Follow up on one written case.
	 *
	 * @param array<string, mixed> $issue The Jira issue.
	 * @param array<string, mixed> $case  The case payload as written.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function written(array $issue, array $case): void {
		$caseUuid = (string) $case['@self']['id'];
		$posted   = $this->notes->sync(
			issue: $issue,
			target: [
				'caseUuid' => $caseUuid,
				'after' => ($this->after ?? new DateTimeImmutable('@0')),
				'userMap' => (array) ($this->settings['userMap'] ?? []),
				'dryRun' => (($this->settings['dryRun'] ?? true) !== false),
			]
		);
		$this->noteCounts = self::sum(counts: $this->noteCounts, more: $posted);
		$this->follow(issue: $issue, caseUuid: $caseUuid);
	}//end written()

	/**
	 * Follow up on a case written for a webhook delivery: where no cursor says
	 * which comments are new, every comment not yet a note is posted (only for a
	 * comment delivery), and the watchers follow.
	 *
	 * @param array<string, mixed> $delivery `issue` (the Jira issue), `case` (the case payload as written) and
	 *                                       `comments` (whether to post the missing comments).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-deliveries-only-name-what-changed-req-jts-010
	 */
	public function delivered(array $delivery): void {
		$caseUuid = (string) $delivery['case']['@self']['id'];
		if ($delivery['comments'] === true) {
			$target = ['caseUuid' => $caseUuid, 'userMap' => (array) ($this->settings['userMap'] ?? [])];
			$posted = $this->notes->syncMissing(issue: $delivery['issue'], target: $target + ['dryRun' => (($this->settings['dryRun'] ?? true) !== false)]);
			$this->noteCounts = self::sum(counts: $this->noteCounts, more: $posted);
		}

		$this->follow(issue: $delivery['issue'], caseUuid: $caseUuid);
	}//end delivered()

	/**
	 * The counts so far.
	 *
	 * @return array{notes: array{posted: int, failed: int}, watchers: array{followed: int, present: int, refused: int, failed: int}} Counts.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-watchers-follow-the-case-req-jts-015
	 */
	public function counts(): array {
		return ['notes' => $this->noteCounts, 'watchers' => $this->followCounts];
	}//end counts()

	/**
	 * Make the issue's watchers follow the case, unless watchers are off.
	 *
	 * @param array<string, mixed> $issue    The Jira issue.
	 * @param string               $caseUuid The case.
	 *
	 * @return void
	 */
	private function follow(array $issue, string $caseUuid): void {
		if ($this->watchers === null) {
			return;
		}

		$target = (array) ($this->settings['cases'] ?? []);
		$ref    = ['register' => (string) ($target['register'] ?? ''), 'schema' => (string) ($target['schema'] ?? ''), 'id' => $caseUuid];
		$this->followCounts = self::sum(counts: $this->followCounts, more: $this->watchers->sync(issue: $issue, case: $ref));
	}//end follow()

	/**
	 * Add counts per key.
	 *
	 * @param array<string, int> $counts The counts so far.
	 * @param array<string, int> $more   The counts to add.
	 *
	 * @return array<string, int> The sums.
	 */
	private static function sum(array $counts, array $more): array {
		foreach ($more as $key => $count) {
			$counts[$key] = (($counts[$key] ?? 0) + $count);
		}

		return $counts;
	}//end sum()
}//end class
