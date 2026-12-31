<?php

/**
 * Turns a public note on a synced case into the comment to post on its issue.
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

use OCA\OpenRegister\Kernel\Contracts\Notes\NoteReaderInterface;

/**
 * Reads the case's reference and the note's text when the deferred job runs. A case that is not a
 * synced issue in scope, or a note that is gone or empty, gives no comment.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
final class IssueNoteComment {
	/**
	 * Constructor.
	 *
	 * @param IssueCaseStore      $cases    The case store.
	 * @param NoteReaderInterface $notes    OpenRegister's note reader.
	 * @param CaseChangeDetector  $detector Parses a case reference.
	 */
	public function __construct(
		private readonly IssueCaseStore $cases,
		private readonly NoteReaderInterface $notes,
		private readonly CaseChangeDetector $detector,
	) {
	}//end __construct()

	/**
	 * The comment for a deferred note entry.
	 *
	 * @param IssueSyncConfig                       $config The sync configuration.
	 * @param array{caseId: string, noteId: string} $entry  The case and the note.
	 *
	 * @return array{repository: string, number: int, body: string}|null The comment, or null.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function commentFor(IssueSyncConfig $config, array $entry): ?array {
		$issue = $this->detector->issueFor(config: $config, reference: $this->cases->referenceOf(caseId: $entry['caseId']));
		if ($issue === null) {
			return null;
		}

		$body = trim((string) ($this->notes->getNote(noteId: (int) $entry['noteId'])['message'] ?? ''));
		if ($body === '') {
			return null;
		}

		return $issue + ['body' => $body];
	}//end commentFor()
}//end class
