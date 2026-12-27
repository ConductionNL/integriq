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
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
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
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-an-administrator-configures-which-issues-sync-to-which-cases-req-its-001
	 */
	public function referenceFor(string $adapter, TrackerIssue $issue): string {
		return $adapter.':'.strtolower($issue->repository).'#'.$issue->number;
	}//end referenceFor()

	/**
	 * The case properties the sync owns. Every other entry of a case's `properties` is the case
	 * system's own and is kept as it is.
	 */
	public const TRACKER_PROPERTIES = ['externeSleutel', 'repository', 'issueNummer', 'issueUrl', 'trackerStatus', 'labels', 'toegewezen', 'mijlpaal'];

	/**
	 * The case fields for an issue: title, description, case type, the external key and the
	 * tracker entries of `properties`, merged over the case's other entries.
	 *
	 * @param TrackerIssue $issue   The issue.
	 * @param CaseContext  $context The configuration, case type and current entries.
	 *
	 * @return array{fields: array<string, mixed>, unmapped: list<string>} The fields, and the logins no user maps.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function caseFor(TrackerIssue $issue, CaseContext $context): array {
		[$assignees, $unmapped] = self::assigneesOf(issue: $issue, config: $context->config);
		$reference = $this->referenceFor(adapter: $context->config->adapter, issue: $issue);
		$values    = $this->trackerValues(issue: $issue, keyed: ['externeSleutel' => $reference, 'toegewezen' => (string) json_encode($assignees)]);

		return [
			'fields' => [
				'title' => $issue->title,
				'description' => $issue->body,
				'caseType' => $context->caseType,
				self::REFERENCE_PROPERTY => $reference,
				'properties' => self::properties(values: $values, context: $context),
			] + self::statusField(issue: $issue, context: $context),
			'unmapped' => $unmapped,
		];
	}//end caseFor()

	/**
	 * The status field to write: the mapped status for a case not synced before, or when
	 * the issue's state or mapped label changed since the last sync; else none, so a
	 * status a handler set in the case is kept.
	 *
	 * @param TrackerIssue $issue   The incoming issue.
	 * @param CaseContext  $context The configuration, case type and stored properties.
	 *
	 * @return array{status?: string}
	 *
	 * @spec openspec/changes/conduction-issues-import/specs/issue-tracker-sync/spec.md#requirement-an-imported-issue-lands-in-the-case-status-its-tracker-state-maps-onto
	 */
	private static function statusField(TrackerIssue $issue, CaseContext $context): array {
		$target = $context->config->statusFor(caseType: $context->caseType, issue: ['labels' => $issue->labels, 'state' => $issue->state]);
		if ($target === null) {
			return [];
		}

		$previous = self::previousIssue(current: $context->current);
		if ($previous !== null && $context->config->statusFor(caseType: $context->caseType, issue: $previous) === $target) {
			return [];
		}

		return ['status' => $target];
	}//end statusField()

	/**
	 * The labels and state the last sync stored on the case, or null when it was never synced.
	 *
	 * @param mixed $current The case's stored property entries.
	 *
	 * @return array{labels: array<int, string>, state: string}|null
	 */
	private static function previousIssue(mixed $current): ?array {
		$stored = self::storedValues(current: $current);
		if (isset($stored['trackerStatus']) === false) {
			return null;
		}

		$state = match ($stored['trackerStatus']) {
			'gesloten' => 'closed',
			default => 'open',
		};

		return ['labels' => (array) json_decode((string) ($stored['labels'] ?? '[]'), true), 'state' => $state];
	}//end previousIssue()

	/**
	 * The case's stored property values by name.
	 *
	 * @param mixed $current The case's stored property entries.
	 *
	 * @return array<string, mixed>
	 */
	private static function storedValues(mixed $current): array {
		$stored = [];
		foreach ((array) $current as $entry) {
			if (is_array($entry) === true && is_string($entry['name'] ?? null) === true) {
				$stored[$entry['name']] = ($entry['value'] ?? null);
			}
		}

		return $stored;
	}//end storedValues()

	/**
	 * The assignees as Nextcloud users where the user map knows them, else as their logins.
	 *
	 * @param TrackerIssue    $issue  The issue.
	 * @param IssueSyncConfig $config The configuration (user map).
	 *
	 * @return array{0: list<string>, 1: list<string>} The assignees, and the logins no user maps.
	 */
	private static function assigneesOf(TrackerIssue $issue, IssueSyncConfig $config): array {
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

		return [$assignees, $unmapped];
	}//end assigneesOf()

	/**
	 * The tracker values by property name, in the package's order.
	 *
	 * @param TrackerIssue          $issue The issue.
	 * @param array<string, string> $keyed The external key (`externeSleutel`) and assignees (`toegewezen`).
	 *
	 * @return array<string, string>
	 */
	private function trackerValues(TrackerIssue $issue, array $keyed): array {
		return [
			'externeSleutel' => $keyed['externeSleutel'],
			'repository' => $issue->repository,
			'issueNummer' => (string) $issue->number,
			'issueUrl' => $issue->url,
			'trackerStatus' => $this->trackerStatus(issue: $issue),
			'labels' => (string) json_encode(array_values($issue->labels)),
			'toegewezen' => $keyed['toegewezen'],
			'mijlpaal' => (string) $issue->milestone,
		];
	}//end trackerValues()

	/**
	 * The case's `properties`: its own entries kept, the tracker entries replaced.
	 *
	 * @param array<string, string> $values  The tracker values by property name.
	 * @param CaseContext           $context The configuration (definition ids) and current entries.
	 *
	 * @return list<array<string, string>>
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private static function properties(array $values, CaseContext $context): array {
		$kept = self::ownEntries(current: $context->current);
		foreach ($values as $name => $value) {
			$kept[] = self::withDefinition(entry: ['name' => $name, 'value' => $value], definitions: $context->config->propertyDefinitions);
		}

		return $kept;
	}//end properties()

	/**
	 * The case's own entries: every entry that is not a tracker entry.
	 *
	 * @param mixed $current The case's current entries.
	 *
	 * @return list<array<string, mixed>>
	 */
	private static function ownEntries(mixed $current): array {
		$kept = [];
		foreach ((array) $current as $entry) {
			if (is_array($entry) === true && in_array(($entry['name'] ?? null), self::TRACKER_PROPERTIES, true) === false) {
				$kept[] = $entry;
			}
		}

		return $kept;
	}//end ownEntries()

	/**
	 * An entry with its property definition id, when the configuration names one.
	 *
	 * @param array{name: string, value: string} $entry       The entry.
	 * @param array<string, string>              $definitions The definition ids by property name.
	 *
	 * @return array<string, string>
	 */
	private static function withDefinition(array $entry, array $definitions): array {
		if (isset($definitions[$entry['name']]) === true) {
			return ['propertyDefinition' => $definitions[$entry['name']]] + $entry;
		}

		return $entry;
	}//end withDefinition()

	/**
	 * The remote state in the Issue case type's terms: `open` or `gesloten`.
	 *
	 * @param TrackerIssue $issue The issue.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function trackerStatus(TrackerIssue $issue): string {
		if ($issue->state === 'closed') {
			return 'gesloten';
		}

		return 'open';
	}//end trackerStatus()
}//end class
