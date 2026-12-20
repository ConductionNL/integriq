<?php

/**
 * A long Jira comment as numbered note parts, as the importer writes it on a case.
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
 * A port of the importer's `transform.split_comment_job`, which the historical
 * load uses for comments on a dossiq case: a comment over the 1,000-character
 * note cap arrives whole as consecutive notes prefixed `(1/3) `, broken at a line
 * end or space in the second half of the room where one is, never truncated.
 * The sync posts the same parts, so a re-read finds the notes the load wrote.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
 */
final class CommentParts {
	/**
	 * Room for the widest part prefix, `(999/999) `.
	 */
	private const PREFIX_ROOM = 10;

	/**
	 * The notes for one comment note: itself when it fits, else its parts.
	 *
	 * @param array<string, mixed> $note The note from `JiraIssueCaseMapper::noteFor()`.
	 *
	 * @return list<array<string, mixed>> The notes to post, in order.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function split(array $note): array {
		if (($note['truncated'] ?? false) !== true) {
			return [$note];
		}

		$chunks = $this->chunks(full: (string) ($note['fullMessage'] ?? $note['message'] ?? ''));
		$parts  = [];
		foreach ($chunks as $index => $chunk) {
			$parts[] = $this->part(note: $note, chunk: ['text' => $chunk, 'number' => ($index + 1), 'of' => count($chunks)]);
		}

		return $parts;
	}//end split()

	/**
	 * One numbered part of a long comment note.
	 *
	 * @param array<string, mixed>                          $note  The whole note.
	 * @param array{text: string, number: int, of: int} $chunk The chunk text with its number and the part count.
	 *
	 * @return array<string, mixed> The part note.
	 */
	private function part(array $note, array $chunk): array {
		$part = array_diff_key($note, ['fullMessage' => true, 'message' => true]) + [
			'message' => '('.$chunk['number'].'/'.$chunk['of'].') '.$chunk['text'],
			'part'    => $chunk['number'],
			'parts'   => $chunk['of'],
		];
		$part['truncated'] = false;
		if (isset($note['jiraCommentId']) === true) {
			$part['jiraCommentId'] = $note['jiraCommentId'].'#'.$chunk['number'];
		}

		return $part;
	}//end part()

	/**
	 * The text cut into chunks that fit with their prefix.
	 *
	 * @param string $full The whole comment.
	 *
	 * @return list<string> The chunks.
	 */
	private function chunks(string $full): array {
		$room   = (JiraIssueCaseMapper::COMMENT_MAX_CHARS - self::PREFIX_ROOM);
		$chunks = [];
		$rest   = $full;
		while ($rest !== '') {
			if (mb_strlen($rest) <= $room) {
				$chunks[] = $rest;
				break;
			}

			$cut      = $this->cut(rest: $rest, room: $room);
			$chunks[] = (string) preg_replace('/\s+$/u', '', mb_substr($rest, 0, $cut));
			$rest     = (string) preg_replace('/^\s+/u', '', mb_substr($rest, $cut));
		}

		return $chunks;
	}//end chunks()

	/**
	 * Where to cut: the last line end or space in the second half of the room, else the room.
	 *
	 * @param string $rest The text left.
	 * @param int    $room The room per chunk.
	 *
	 * @return int The cut, in characters.
	 */
	private function cut(string $rest, int $room): int {
		$window = mb_substr($rest, 0, $room);
		$best   = -1;
		foreach (["\n", ' '] as $break) {
			$found = mb_strrpos($window, $break, intdiv($room, 2));
			if ($found !== false && $found > $best) {
				$best = $found;
			}
		}

		if ($best > 0) {
			return $best;
		}

		return $room;
	}//end cut()
}//end class
