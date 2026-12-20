<?php

/**
 * Maps a page of Tempo worklogs to time entries linked to their cases.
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

use Throwable;

/**
 * Finds the case of each worklog and maps it with {@see TempoWorklogMapper}.
 *
 * Tempo names a worklog's issue by id only. Keys come from the issue read of the
 * same run, and an `id in (...)` lookup for issues that did not change. The case
 * uuid is derived from the issue id (design D3), so no case is looked up.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-become-humaniq-time-entries-req-jts-005
 */
final class WorklogEntries {
	/**
	 * Issue ids resolved to keys per lookup call.
	 */
	public const KEY_LOOKUP_CHUNK = 100;

	/**
	 * Constructor.
	 *
	 * @param SourceReader $reader Reads Jira, for the key lookup.
	 */
	public function __construct(
		private readonly SourceReader $reader,
	) {
	}//end __construct()

	/**
	 * The time entries of the worklogs; a worklog that cannot be mapped is null.
	 *
	 * @param list<array<string, mixed>> $worklogs  The worklogs.
	 * @param array<string, string>      $issueKeys Issue id => key known from the issue read.
	 *
	 * @return list<list<array<string, mixed>>|null> Per worklog, its entries or null.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-tempo-worklogs-become-humaniq-time-entries-req-jts-005
	 */
	public function map(array $worklogs, array $issueKeys): array {
		$issueKeys = $this->withMissingKeys(worklogs: $worklogs, issueKeys: $issueKeys);
		$caseIndex = $this->caseIndex(issueKeys: $issueKeys);
		$mapper    = new TempoWorklogMapper(issueKeys: $issueKeys, caseIndex: $caseIndex);
		$out       = [];
		foreach ($worklogs as $worklog) {
			try {
				$out[] = $mapper->entries(worklog: $worklog);
			} catch (Throwable) {
				$out[] = null;
			}
		}

		return $out;
	}//end map()

	/**
	 * The case uuid per issue key.
	 *
	 * @param array<string, string> $issueKeys Issue id => key.
	 *
	 * @return array<string, string> Issue key => case uuid.
	 */
	private function caseIndex(array $issueKeys): array {
		$caseIndex = [];
		foreach ($issueKeys as $id => $key) {
			$caseIndex[$key] = (new JiraIds())->uuid(kind: JiraIssueCaseMapper::CASE_KIND, ident: (string)$id);
		}

		return $caseIndex;
	}//end caseIndex()

	/**
	 * Resolve the keys of the issues the worklogs book on that the issue read did not see.
	 *
	 * @param list<array<string, mixed>> $worklogs  The worklogs.
	 * @param array<string, string>      $issueKeys Issue id => key known so far.
	 *
	 * @return array<string, string> Issue id => key.
	 */
	private function withMissingKeys(array $worklogs, array $issueKeys): array {
		$ids     = array_map(static fn (array $worklog): string => (string)($worklog['issue']['id'] ?? ''), $worklogs);
		$missing = array_unique(array_filter($ids, static fn (string $id): bool => preg_match('/^\d+$/', $id) === 1 && isset($issueKeys[$id]) === false));
		$pager   = new JiraIssuePager(reader: $this->reader);
		foreach (array_chunk(array_values($missing), self::KEY_LOOKUP_CHUNK) as $chunk) {
			$read = $pager->fetch(jql: 'id in (' . implode(', ', $chunk) . ')', options: ['fields' => ['key']]);
			foreach ($read->items as $issue) {
				$issueKeys[(string)($issue['id'] ?? '')] = (string)($issue['key'] ?? '');
			}
		}

		return $issueKeys;
	}//end withMissingKeys()
}//end class
