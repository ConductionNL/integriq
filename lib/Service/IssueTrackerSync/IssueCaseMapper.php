<?php

/**
 * Turns a tracker issue into the fields of its case.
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

/**
 * Maps a {@see TrackerIssue} onto the case fields of the Issue case type (title, description and
 * the tracker fields of dossiq's conduction-issues package). Assignees go through the user map; an
 * unmapped login is kept as the login and reported, so the caller can log it (REQ-ITS-003).
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class IssueCaseMapper {

	/**
	 * The case property holding the external key that finds the case again.
	 */
	public const REFERENCE_PROPERTY = 'externalReference';

	/**
	 * The external key of an issue: adapter, repository and number.
	 *
	 * @param string       $adapter The adapter id.
	 * @param TrackerIssue $issue   The issue.
	 *
	 * @return string Such as `github:example-org/example-repo#42`.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	public function referenceFor(string $adapter, TrackerIssue $issue): string {
		return $adapter.':'.strtolower($issue->repository).'#'.$issue->number;
	}//end referenceFor()

	/**
	 * The case fields for an issue.
	 *
	 * @param TrackerIssue    $issue    The issue.
	 * @param IssueSyncConfig $config   The configuration (user map, adapter).
	 * @param string          $caseType The case type identifier.
	 *
	 * @return array{fields: array<string, mixed>, unmapped: list<string>} The fields, and the logins no user maps.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function caseFor(TrackerIssue $issue, IssueSyncConfig $config, string $caseType): array {
		$assignees = [];
		$unmapped  = [];
		foreach ($issue->assignees as $login) {
			$user = $config->userFor(login: (string) $login);
			if ($user === null) {
				$unmapped[] = (string) $login;
				$user       = (string) $login;
			}

			$assignees[] = $user;
		}

		$reference = $this->referenceFor(adapter: $config->adapter, issue: $issue);

		return [
			'fields' => [
				'title' => $issue->title,
				'description' => $issue->body,
				'caseType' => $caseType,
				self::REFERENCE_PROPERTY => $reference,
				'externeSleutel' => $reference,
				'repository' => $issue->repository,
				'issueNummer' => $issue->number,
				'issueUrl' => $issue->url,
				'trackerStatus' => $this->trackerStatus(issue: $issue),
				'labels' => array_values($issue->labels),
				'toegewezen' => $assignees,
				'mijlpaal' => $issue->milestone,
			],
			'unmapped' => $unmapped,
		];
	}//end caseFor()

	/**
	 * The remote state as one value: `open`, or `closed` with its reason.
	 *
	 * @param TrackerIssue $issue The issue.
	 *
	 * @return string Such as `open`, `closed:completed` or `closed:not_planned`.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function trackerStatus(TrackerIssue $issue): string {
		if ($issue->state !== 'closed' || $issue->stateReason === null || $issue->stateReason === '') {
			return $issue->state;
		}

		return $issue->state.':'.$issue->stateReason;
	}//end trackerStatus()
}//end class
