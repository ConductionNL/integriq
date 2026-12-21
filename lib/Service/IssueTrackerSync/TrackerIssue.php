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
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
 */
final class TrackerIssue {
	/**
	 * The repository, owner/name.
	 *
	 * @var string
	 */
	public readonly string $repository;

	/**
	 * The issue number in the repository.
	 *
	 * @var int
	 */
	public readonly int $number;

	/**
	 * The issue's web link.
	 *
	 * @var string
	 */
	public readonly string $url;

	/**
	 * The title.
	 *
	 * @var string
	 */
	public readonly string $title;

	/**
	 * The body, empty when the issue has none.
	 *
	 * @var string
	 */
	public readonly string $body;

	/**
	 * open or closed.
	 *
	 * @var string
	 */
	public readonly string $state;

	/**
	 * Why it closed (completed, not_planned), or null.
	 *
	 * @var string|null
	 */
	public readonly ?string $stateReason;

	/**
	 * The label names.
	 *
	 * @var list<string>
	 */
	public readonly array $labels;

	/**
	 * The assignee logins.
	 *
	 * @var list<string>
	 */
	public readonly array $assignees;

	/**
	 * The milestone title, or null.
	 *
	 * @var string|null
	 */
	public readonly ?string $milestone;

	/**
	 * The tracker's last change time, ISO 8601 UTC.
	 *
	 * @var string
	 */
	public readonly string $updatedAt;

	/**
	 * Constructor.
	 *
	 * @param array<string, mixed> $values The fields, keyed by property name; a missing one takes its default.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function __construct(array $values) {
		$this->repository = (string) ($values['repository'] ?? '');
		$this->number = (int) ($values['number'] ?? 0);
		$this->url = (string) ($values['url'] ?? '');
		$this->title = (string) ($values['title'] ?? '');
		$this->body = (string) ($values['body'] ?? '');
		$this->state = (string) ($values['state'] ?? '');
		$this->stateReason = self::stringOrNull(value: ($values['stateReason'] ?? null));
		$this->labels = (array) ($values['labels'] ?? []);
		$this->assignees = (array) ($values['assignees'] ?? []);
		$this->milestone = self::stringOrNull(value: ($values['milestone'] ?? null));
		$this->updatedAt = (string) ($values['updatedAt'] ?? '');
	}//end __construct()

	/**
	 * A string as given, anything else as null.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string|null
	 */
	private static function stringOrNull(mixed $value): ?string {
		if (is_string($value) === true) {
			return $value;
		}

		return null;
	}//end stringOrNull()
}//end class
