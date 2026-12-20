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
	 * @param DateTimeImmutable    $after    Comments created after this moment are new.
	 * @param array<string, mixed> $settings The sync settings.
	 */
	public function __construct(
		private readonly CaseNotes $notes,
		private readonly ?CaseWatchers $watchers,
		private readonly DateTimeImmutable $after,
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
			caseUuid: $caseUuid,
			after: $this->after,
			userMap: (array) ($this->settings['userMap'] ?? []),
			dryRun: (($this->settings['dryRun'] ?? true) !== false)
		);
		$this->noteCounts = self::sum(counts: $this->noteCounts, more: $posted);
		if ($this->watchers === null) {
			return;
		}

		$target = (array) ($this->settings['cases'] ?? []);
		$ref    = ['register' => (string) ($target['register'] ?? ''), 'schema' => (string) ($target['schema'] ?? ''), 'id' => $caseUuid];
		$this->followCounts = self::sum(counts: $this->followCounts, more: $this->watchers->sync(issue: $issue, case: $ref));
	}//end written()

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
