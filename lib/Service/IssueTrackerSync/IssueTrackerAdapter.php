<?php

/**
 * The verbs every issue-tracker adapter offers the sync.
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
 * Design D1 of issue-tracker-sync: the sync talks to a tracker only through these verbs, so a GitLab
 * or Jira adapter can follow GitHub without changing the sync. The write verbs (update, comment)
 * join with their caller, the outbound writer (task 4.1).
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
 */
interface IssueTrackerAdapter {
	/**
	 * The issues of one repository changed at or after a time, oldest first.
	 *
	 * @param string      $repository The repository, owner/name.
	 * @param string|null $since      ISO 8601 UTC, or null for every open issue (the first backfill).
	 *
	 * @return list<TrackerIssue> The changed issues.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function listChangedSince(string $repository, ?string $since): array;

	/**
	 * Every issue of one repository, open and closed, oldest change first (a backfill that asks
	 * for closed issues too).
	 *
	 * @param string $repository The repository, owner/name.
	 *
	 * @return list<TrackerIssue> The issues.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function listAll(string $repository): array;

	/**
	 * One issue.
	 *
	 * @param string $repository The repository, owner/name.
	 * @param int    $number     The issue number.
	 *
	 * @return TrackerIssue The issue.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-polling-backfills-and-catches-missed-events-req-its-004
	 */
	public function get(string $repository, int $number): TrackerIssue;

	/**
	 * Write changed fields to one issue: title, body, state with its reason, labels.
	 *
	 * @param array{repository: string, number: int} $issue  The issue: repository (owner/name) and number.
	 * @param array<string, mixed>                  $fields The fields in the tracker's own names.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function update(array $issue, array $fields): void;

	/**
	 * Post a comment on one issue.
	 *
	 * @param array{repository: string, number: int} $issue The issue: repository (owner/name) and number.
	 * @param string                                $body  The comment text.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function comment(array $issue, string $body): void;

	/**
	 * Create a new issue in a repository.
	 *
	 * @param string               $repository The repository, owner/name.
	 * @param array<string, mixed> $fields     The tracker's field names: title, body, labels.
	 *
	 * @return TrackerIssue The created issue, with its number and URL.
	 *
	 * @spec openspec/changes/archive/2026-12-20-case-publish-to-github/specs/issue-tracker-sync/spec.md#requirement-a-case-is-published-as-a-new-issue-req-its-010
	 */
	public function create(string $repository, array $fields): TrackerIssue;

	/**
	 * Parse a webhook delivery the caller has already verified (REQ-WHS-003).
	 *
	 * @param array<string, string> $headers The delivery's headers, names in any case.
	 * @param string                $body    The raw body.
	 *
	 * @return TrackerEvent|null The event, or null for an event type the sync does not handle.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function parseEvent(array $headers, string $body): ?TrackerEvent;
}//end interface
