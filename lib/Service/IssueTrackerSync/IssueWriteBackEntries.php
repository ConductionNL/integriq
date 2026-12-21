<?php

/**
 * Decides whether a case change or a case note writes back to its issue.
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
 * The one entry point the write-back listeners use: nothing writes back while no repository is
 * configured or while the inbound sync itself is saving (REQ-ITS-007); a case update yields the
 * changed fields (CaseChangeDetector), a note its case and note id.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
final class IssueWriteBackEntries {
	/**
	 * Constructor.
	 *
	 * @param IssueSyncSettings  $settings The stored configuration.
	 * @param CaseChangeDetector $detector Finds the fields that write back.
	 * @param InboundWriteGuard  $guard    Tells a save of the inbound sync apart.
	 */
	public function __construct(
		private readonly IssueSyncSettings $settings,
		private readonly CaseChangeDetector $detector,
		private readonly InboundWriteGuard $guard=new InboundWriteGuard(),
	) {
	}//end __construct()

	/**
	 * The write-back entry of a case update, or null when nothing writes back.
	 *
	 * @param array{before: array<string, mixed>, after: array<string, mixed>} $versions The case before and after the update.
	 *
	 * @return array{repository: string, number: int, changed: array<string, mixed>}|null The entry.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function forUpdate(array $versions): ?array {
		$config = $this->activeConfig();
		if ($config === null) {
			return null;
		}

		return $this->detector->detect(config: $config, versions: $versions);
	}//end forUpdate()

	/**
	 * The write-back entry of a public case note, or null when nothing writes back.
	 *
	 * @param string $caseId The case's id.
	 * @param string $noteId The note's id.
	 *
	 * @return array{caseId: string, noteId: string}|null The entry.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function forNote(string $caseId, string $noteId): ?array {
		if ($this->activeConfig() === null) {
			return null;
		}

		return ['caseId' => $caseId, 'noteId' => $noteId];
	}//end forNote()

	/**
	 * The configuration when a write-back may run now, else null.
	 *
	 * @return IssueSyncConfig|null The configuration.
	 */
	private function activeConfig(): ?IssueSyncConfig {
		if ($this->guard->active() === true) {
			return null;
		}

		$config = $this->settings->current();
		if ($config->repositories === []) {
			return null;
		}

		return $config;
	}//end activeConfig()
}//end class
