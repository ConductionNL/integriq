<?php

/**
 * Marks the case of an issue deleted in Jira.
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
 * An `issue-deleted` delivery cannot be read back from Jira, so the case is
 * found by its deterministic uuid and given the `removed-in-jira` status.
 * Nothing is deleted.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
 */
final class JiraCaseRemoval {
	/**
	 * Constructor.
	 *
	 * @param CaseIndex      $cases    Finds the stored case.
	 * @param ObjectUpserter $upserter Writes the mark.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function __construct(
		private readonly CaseIndex $cases,
		private readonly ObjectUpserter $upserter,
	) {
	}//end __construct()

	/**
	 * Mark the case of a deleted issue.
	 *
	 * @param array<string, mixed> $target  The register and schema of the cases, and `dryRun` (count only).
	 * @param string               $issueId The Jira issue id.
	 *
	 * @return string `removed-in-jira`, `unchanged` (already marked), `unknown-case` or `failed`.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-driven-by-jira-webhooks-req-jts-008
	 */
	public function mark(array $target, string $issueId): string {
		$case = $this->cases->find(uuid: (new JiraIds())->uuid(kind: JiraIssueCaseMapper::CASE_KIND, ident: $issueId));
		if ($case === null) {
			return 'unknown-case';
		}

		$mark = new RemovedInJiraMark();
		if ($mark->isMarked(case: $case) === true) {
			return PayloadDiff::UNCHANGED;
		}

		return $this->write(target: $target, payload: $mark->payload(case: $case));
	}//end mark()

	/**
	 * Write the removed-in-jira mark.
	 *
	 * @param array<string, mixed> $target  The register and schema of the cases, and `dryRun`.
	 * @param array<string, mixed> $payload The mark.
	 *
	 * @return string `removed-in-jira` or `failed`.
	 */
	private function write(array $target, array $payload): string {
		try {
			$this->upserter->upsert(
				register: (string) ($target['register'] ?? ''),
				schema: (string) ($target['schema'] ?? ''),
				payload: $payload,
				dryRun: (($target['dryRun'] ?? true) !== false)
			);
		} catch (Throwable) {
			return 'failed';
		}

		return JiraReconcile::REMOVED;
	}//end write()
}//end class
