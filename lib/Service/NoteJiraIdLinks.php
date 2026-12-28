<?php

/**
 * Integriq NoteJiraIdLinks: the jira-comments contracts a case's synced notes still need.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://github.com/ConductionNL/integriq
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-synced-notes-hand-their-jira-comment-ids-to-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

/**
 * Reads the Jira comment id from a note's source link and builds the `jira-comments` contract
 * that links it to the note. A note people wrote in dossiq has no Jira source link and gets none.
 */
class NoteJiraIdLinks {

	/**
	 * The synchronization of Jira comments to notes.
	 */
	public const SYNCHRONIZATION = 'jira-comments';

	/**
	 * The Jira comment id of a synced note, or null for a note that did not come from Jira.
	 *
	 * @param array<string, mixed> $note A note as the note reader gives it.
	 *
	 * @return string|null The comment id (`<id>#<n>` for a part of a long comment).
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-synced-notes-hand-their-jira-comment-ids-to-contracts
	 */
	public function commentIdOf(array $note): ?string {
		$source = ($note['sourceLink'] ?? null);
		if (is_array($source) === false || (string) ($source['system'] ?? '') !== 'jira') {
			return null;
		}

		$id = trim((string) ($source['externalId'] ?? ''));
		if ($id === '') {
			return null;
		}

		return $id;
	}//end commentIdOf()

	/**
	 * The contracts to create for the synced notes that have none yet.
	 *
	 * @param list<array<string, mixed>> $notes  The notes of one case.
	 * @param list<string>               $linked The comment ids that already have a contract.
	 *
	 * @return list<array<string, mixed>> One contract per unlinked Jira note.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-synced-notes-hand-their-jira-comment-ids-to-contracts
	 */
	public function missing(array $notes, array $linked): array {
		$contracts = [];
		foreach ($notes as $note) {
			$id = $this->commentIdOf(note: $note);
			if ($id === null || in_array($id, $linked, true) === true) {
				continue;
			}

			$linked[]    = $id;
			$source      = (array) $note['sourceLink'];
			$metadata    = (array) ($source['metadata'] ?? []);
			$contracts[] = [
				'synchronizationId' => self::SYNCHRONIZATION,
				'originId'          => $id,
				'originKey'         => (string) ($metadata['originalAuthorId'] ?? ''),
				'targetId'          => (string) ($note['id'] ?? ''),
				'originHash'        => $this->hashOf(version: (string) ($source['version'] ?? '')),
			];
		}

		return $contracts;
	}//end missing()

	/**
	 * The hash the comment step computes over a comment's `updated`, so an unchanged comment is skipped.
	 *
	 * The contract step hashes the value at its `hashPosition` as `md5(serialize(value))`.
	 *
	 * @param string $version The comment's last change as the note's source link keeps it.
	 *
	 * @return string|null The hash, or null when the note keeps no version.
	 */
	private function hashOf(string $version): ?string {
		if ($version === '') {
			return null;
		}

		return md5(serialize($version));
	}//end hashOf()
}//end class
