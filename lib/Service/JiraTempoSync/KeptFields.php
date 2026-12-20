<?php

/**
 * Fields another process owns once an object exists.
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
 * Keeps what another process owns when the sync updates a stored object.
 *
 * The sync writes a new case's publication state (`publicatie:*` tags,
 * `publicatieStatus`, `publishTarget`); after that, publishing owns it. On an
 * update the stored tags with a kept prefix and the stored property entries with
 * a kept name replace what the mapping produced, so a re-read of the issue never
 * puts a published case back to "not yet". On a create nothing changes.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
 */
final class KeptFields {

	/**
	 * The fields to write, with the kept parts taken from the stored object.
	 *
	 * @param array<string,mixed>|null                                       $stored The stored object, null when it does not exist.
	 * @param array<string,mixed>                                            $fields The mapped fields.
	 * @param array{tagPrefixes?: list<string>, properties?: list<string>} $keep   What is kept on update.
	 *
	 * @return array<string,mixed> The fields to write.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function apply(array|null $stored, array $fields, array $keep): array {
		if ($stored === null) {
			return $fields;
		}

		$prefixes = (array)($keep['tagPrefixes'] ?? []);
		if ($prefixes !== [] && isset($fields['tags']) === true) {
			$fields['tags'] = $this->tags(stored: (array)($stored['tags'] ?? []), mapped: (array)$fields['tags'], prefixes: $prefixes);
		}

		$names = (array)($keep['properties'] ?? []);
		if ($names !== [] && isset($fields['properties']) === true) {
			$fields['properties'] = $this->properties(stored: (array)($stored['properties'] ?? []), mapped: (array)$fields['properties'], names: $names);
		}

		return $fields;
	}//end apply()

	/**
	 * Mapped tags without the kept prefixes, then the stored tags with them.
	 *
	 * @param array<int,mixed> $stored   The stored tags.
	 * @param array<int,mixed> $mapped   The mapped tags.
	 * @param list<string>     $prefixes The kept prefixes.
	 *
	 * @return list<string> The tags to write.
	 */
	private function tags(array $stored, array $mapped, array $prefixes): array {
		$tags = [];
		foreach ($mapped as $tag) {
			if (is_string($tag) === true && $this->kept(tag: $tag, prefixes: $prefixes) === false) {
				$tags[] = $tag;
			}
		}

		foreach ($stored as $tag) {
			if (is_string($tag) === true && $this->kept(tag: $tag, prefixes: $prefixes) === true) {
				$tags[] = $tag;
			}
		}

		return array_values(array_unique($tags));
	}//end tags()

	/**
	 * Whether a tag starts with one of the kept prefixes.
	 *
	 * @param string       $tag      The tag.
	 * @param list<string> $prefixes The kept prefixes.
	 *
	 * @return bool True when it is kept.
	 */
	private function kept(string $tag, array $prefixes): bool {
		foreach ($prefixes as $prefix) {
			if (str_starts_with($tag, $prefix) === true) {
				return true;
			}
		}

		return false;
	}//end kept()

	/**
	 * Mapped property entries, each kept name replaced by its stored entry (or dropped when none is stored).
	 *
	 * @param array<int,mixed> $stored The stored entries.
	 * @param array<int,mixed> $mapped The mapped entries.
	 * @param list<string>     $names  The kept property names.
	 *
	 * @return list<mixed> The entries to write.
	 */
	private function properties(array $stored, array $mapped, array $names): array {
		$entries = [];
		foreach ($mapped as $entry) {
			if (in_array(($entry['name'] ?? null), $names, true) === false) {
				$entries[] = $entry;
			}
		}

		foreach ($stored as $entry) {
			if (is_array($entry) === true && in_array(($entry['name'] ?? null), $names, true) === true) {
				$entries[] = $entry;
			}
		}

		return $entries;
	}//end properties()
}//end class
