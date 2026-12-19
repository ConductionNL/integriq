<?php

/**
 * One issue as an issue tracker reports it, in tracker-neutral fields.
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
 * An issue in tracker-neutral fields (design D1 of issue-tracker-sync). Adapters build it; nothing
 * outside an adapter knows a tracker's payload shape.
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class TrackerIssue {
	/**
	 * Constructor.
	 *
	 * @param string        $repository  The repository, owner/name.
	 * @param int           $number      The issue number in the repository.
	 * @param string        $url         The issue's web link.
	 * @param string        $title       The title.
	 * @param string        $body        The body, empty when the issue has none.
	 * @param string        $state       open or closed.
	 * @param string|null   $stateReason Why it closed (completed, not_planned), or null.
	 * @param list<string>  $labels      The label names.
	 * @param list<string>  $assignees   The assignee logins.
	 * @param string|null   $milestone   The milestone title, or null.
	 * @param string        $updatedAt   The tracker's last change time, ISO 8601 UTC.
	 *
	 * @SuppressWarnings(PHPMD.ExcessiveParameterList) A value object: one promoted, readonly
	 * parameter per synced field (design D2), named at every call site.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function __construct(
		public readonly string $repository,
		public readonly int $number,
		public readonly string $url,
		public readonly string $title,
		public readonly string $body,
		public readonly string $state,
		public readonly ?string $stateReason,
		public readonly array $labels,
		public readonly array $assignees,
		public readonly ?string $milestone,
		public readonly string $updatedAt,
	) {
	}//end __construct()
}//end class
