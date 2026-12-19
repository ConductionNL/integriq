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
	 * The case properties the sync owns. Every other entry of a case's `properties` is the case
	 * system's own and is kept as it is.
	 */
	public const TRACKER_PROPERTIES = ['externeSleutel', 'repository', 'issueNummer', 'issueUrl', 'trackerStatus', 'labels', 'toegewezen', 'mijlpaal'];

	/**
	 * The case fields for an issue: title, description, case type, the external key and the
	 * tracker entries of `properties`, merged over the case's other entries.
	 *
	 * @param TrackerIssue                     $issue    The issue.
	 * @param IssueSyncConfig                  $config   The configuration (user map, adapter, definitions).
	 * @param string                           $caseType The case type id.
	 * @param list<array<string, mixed>>|mixed $current  The case's current `properties`, if any.
	 *
	 * @return array{fields: array<string, mixed>, unmapped: list<string>} The fields, and the logins no user maps.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	public function caseFor(TrackerIssue $issue, IssueSyncConfig $config, string $caseType, mixed $current=[]): array {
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
		$values    = [
			'externeSleutel' => $reference,
			'repository' => $issue->repository,
			'issueNummer' => (string) $issue->number,
			'issueUrl' => $issue->url,
			'trackerStatus' => $this->trackerStatus(issue: $issue),
			'labels' => (string) json_encode(array_values($issue->labels)),
			'toegewezen' => (string) json_encode($assignees),
			'mijlpaal' => (string) $issue->milestone,
		];

		return [
			'fields' => [
				'title' => $issue->title,
				'description' => $issue->body,
				'caseType' => $caseType,
				self::REFERENCE_PROPERTY => $reference,
				'properties' => $this->properties(values: $values, config: $config, current: $current),
			],
			'unmapped' => $unmapped,
		];
	}//end caseFor()

	/**
	 * The case's `properties`: its own entries kept, the tracker entries replaced.
	 *
	 * @param array<string, string> $values  The tracker values by property name.
	 * @param IssueSyncConfig       $config  The configuration (definition ids).
	 * @param mixed                 $current The case's current entries.
	 *
	 * @return list<array<string, string>>
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function properties(array $values, IssueSyncConfig $config, mixed $current): array {
		$kept = [];
		if (is_array($current) === false) {
			$current = [];
		}

		foreach ($current as $entry) {
			if (is_array($entry) === true && in_array(($entry['name'] ?? null), self::TRACKER_PROPERTIES, true) === false) {
				$kept[] = $entry;
			}
		}

		foreach ($values as $name => $value) {
			$entry = ['name' => $name, 'value' => $value];
			if (isset($config->propertyDefinitions[$name]) === true) {
				$entry = ['propertyDefinition' => $config->propertyDefinitions[$name]] + $entry;
			}

			$kept[] = $entry;
		}

		return $kept;
	}//end properties()

	/**
	 * The remote state in the Issue case type's terms: `open` or `gesloten`.
	 *
	 * @param TrackerIssue $issue The issue.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-github-events-update-the-case-req-its-003
	 */
	private function trackerStatus(TrackerIssue $issue): string {
		if ($issue->state === 'closed') {
			return 'gesloten';
		}

		return 'open';
	}//end trackerStatus()
}//end class
