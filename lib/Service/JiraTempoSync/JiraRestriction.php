<?php

/**
 * Whether a Jira issue carries an issue restriction.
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

/**
 * Tells restricted Jira issues apart, so the sync can hold them back.
 *
 * A restricted issue is visible only to the groups or project roles its
 * restriction names. Until such an issue maps to a confidential case with an
 * access grant for those groups, the sync skips it and counts it, so it never
 * becomes a case every case reader can open (coordinator decision, 20 Dec 2026).
 *
 * Jira Cloud returns `fields.issuerestriction` on every issue, restricted or
 * not (`{"issuerestrictions": {}, "shouldDisplay": true}`): the test is a
 * non-empty `issuerestrictions`, never the field's presence.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-restricted-jira-issues-are-held-back-req-jts-017
 */
final class JiraRestriction {

	/**
	 * Whether the issue has a restriction set.
	 *
	 * @param array<string, mixed> $issue The Jira issue.
	 *
	 * @return bool True when restricted.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-restricted-jira-issues-are-held-back-req-jts-017
	 */
	public function restricted(array $issue): bool {
		$restrictions = ($issue['fields']['issuerestriction']['issuerestrictions'] ?? null);
		if (is_array($restrictions) === false) {
			return false;
		}

		foreach ($restrictions as $restriction) {
			if ($restriction !== [] && $restriction !== null && $restriction !== '') {
				return true;
			}
		}

		return false;
	}//end restricted()

	/**
	 * Split a read into the issues the sync may write and the restricted count.
	 *
	 * @param list<array<string, mixed>> $issues The issues of one read.
	 *
	 * @return array{issues: list<array<string, mixed>>, restricted: int} The writable issues and how many were held back.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-restricted-jira-issues-are-held-back-req-jts-017
	 */
	public function split(array $issues): array {
		$kept = [];
		$held = 0;
		foreach ($issues as $issue) {
			if ($this->restricted(issue: $issue) === true) {
				$held++;
				continue;
			}

			$kept[] = $issue;
		}

		return ['issues' => $kept, 'restricted' => $held];
	}//end split()
}//end class
