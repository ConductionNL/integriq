<?php

/**
 * Files notes on synced cases through OpenRegister's notes.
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

use OCA\OpenRegister\Kernel\Contracts\ListQuery;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteReaderInterface;
use OCA\OpenRegister\Kernel\Contracts\Notes\NoteWriterInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\NoteAuthor;
use OCA\OpenRegister\Kernel\Contracts\Value\NoteDraft;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectNotesQuery;
use Throwable;

/**
 * A {@see NoteSink} over OpenRegister's note writer, the route the issue-tracker sync takes.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
 */
final class OpenRegisterNoteSink implements NoteSink {
	/**
	 * Notes read per page.
	 *
	 * @var int
	 */
	private const PAGE = 100;

	/**
	 * Constructor.
	 *
	 * @param NoteWriterInterface $notes OpenRegister's note writer.
	 * @param NoteReaderInterface $reader OpenRegister's note reader.
	 */
	public function __construct(
		private readonly NoteWriterInterface $notes,
		private readonly NoteReaderInterface $reader,
	) {
	}//end __construct()

	/**
	 * Post one note.
	 *
	 * @param string               $caseUuid The case.
	 * @param array<string, mixed> $note     `message` and `author` (the Nextcloud user, or null for the acting account).
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function post(string $caseUuid, array $note): void {
		$draft  = new NoteDraft(objectUuid: $caseUuid, message: (string) ($note['message'] ?? ''));
		$userId = ($note['author'] ?? null);
		if ($userId === null) {
			$this->notes->createNote(draft: $draft);
			return;
		}

		$this->notes->postNote(draft: $draft, author: new NoteAuthor(type: 'users', id: (string) $userId));
	}//end post()

	/**
	 * The messages of the notes already on the case, read page by page.
	 *
	 * @param string $caseUuid The case.
	 *
	 * @return list<string>|null The messages, or null when a page cannot be read.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-deliveries-only-name-what-changed-req-jts-010
	 */
	public function messages(string $caseUuid): array|null {
		$messages = [];
		$offset   = 0;
		do {
			$page = $this->page(caseUuid: $caseUuid, offset: $offset);
			if ($page === null) {
				return null;
			}

			array_push($messages, ...array_map(static fn (array $note): string => (string)($note['message'] ?? ''), $page));
			$offset += self::PAGE;
			$full    = (count($page) === self::PAGE);
		} while ($full === true);

		return $messages;
	}//end messages()

	/**
	 * One page of the notes on a case.
	 *
	 * @param string $caseUuid The case.
	 * @param int    $offset   The offset of the page.
	 *
	 * @return list<array<string, mixed>>|null The notes, or null when the page cannot be read.
	 */
	private function page(string $caseUuid, int $offset): array|null {
		try {
			$query = new ObjectNotesQuery(objectUuid: $caseUuid, page: new ListQuery(limit: self::PAGE, offset: $offset));

			return array_values($this->reader->listNotes(query: $query));
		} catch (Throwable) {
			return null;
		}
	}//end page()
}//end class
