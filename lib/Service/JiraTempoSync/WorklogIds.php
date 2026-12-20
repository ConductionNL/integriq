<?php

/**
 * The time entry ids one Tempo worklog becomes.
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

use InvalidArgumentException;

/**
 * The ids {@see TempoWorklogMapper::entries()} gives one worklog, split parts
 * included, so the reconcile recognises every entry a listed worklog accounts for.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-become-humaniq-time-entries-req-jts-005
 */
final class WorklogIds {
	/**
	 * The entry ids of one worklog; none for a worklog without a Tempo id.
	 *
	 * @param array<string, mixed> $worklog The Tempo worklog.
	 *
	 * @return list<string> The entry uuids.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-become-humaniq-time-entries-req-jts-005
	 */
	public function entryIds(array $worklog): array {
		try {
			$entries = (new TempoWorklogMapper())->entries(worklog: $worklog, issueKeys: [], caseIndex: []);
		} catch (InvalidArgumentException) {
			return [];
		}

		return array_map(static fn (array $entry): string => (string)$entry['@self']['id'], $entries);
	}//end entryIds()
}//end class
