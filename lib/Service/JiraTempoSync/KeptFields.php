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
	 * What is kept on update.
	 *
	 * @param array{tagPrefixes?: list<string>, properties?: list<string>, fields?: list<string>} $keep The kept tag prefixes,
	 *                                                                                                  property names and top-level fields.
	 */
	public function __construct(
		private readonly array $keep=[],
	) {
	}//end __construct()

	/**
	 * The fields to write, with the kept parts taken from the stored object.
	 *
	 * @param array<string,mixed>|null $stored The stored object, null when it does not exist.
	 * @param array<string,mixed>      $fields The mapped fields.
	 *
	 * @return array<string,mixed> The fields to write.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-jira-issues-become-dossiq-issue-cases-req-jts-007
	 */
	public function apply(array|null $stored, array $fields): array {
		if ($stored === null) {
			return $fields;
		}

		$fields = $this->keepProperties(stored: $stored, fields: $this->keepTags(stored: $stored, fields: $fields));

		return $this->keepFields(stored: $stored, fields: $fields);
	}//end apply()

	/**
	 * Top-level fields the target owns after the create: the stored value stands, and an absent one stays absent.
	 *
	 * @param array<string, mixed> $stored The stored object.
	 * @param array<string, mixed> $fields The payload's fields.
	 *
	 * @return array<string, mixed> The fields.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	private function keepFields(array $stored, array $fields): array {
		foreach ((array)($this->keep['fields'] ?? []) as $name) {
			unset($fields[$name]);
			if (array_key_exists($name, $stored) === true) {
				$fields[$name] = $stored[$name];
			}
		}

		return $fields;
	}//end keepFields()

	/**
	 * Mapped tags without the kept prefixes, then the stored tags with them.
	 *
	 * @param array<string,mixed> $stored The stored object.
	 * @param array<string,mixed> $fields The mapped fields.
	 *
	 * @return array<string,mixed> The fields with the tags to write.
	 */
	private function keepTags(array $stored, array $fields): array {
		if (($this->keep['tagPrefixes'] ?? []) === [] || isset($fields['tags']) === false) {
			return $fields;
		}

		$mapped = array_filter((array)$fields['tags'], fn (mixed $tag): bool => is_string($tag) === true && $this->kept(tag: $tag) === false);
		$kept   = array_filter((array)($stored['tags'] ?? []), fn (mixed $tag): bool => is_string($tag) === true && $this->kept(tag: $tag) === true);
		$fields['tags'] = array_values(array_unique([...$mapped, ...$kept]));

		return $fields;
	}//end keepTags()

	/**
	 * Whether a tag starts with one of the kept prefixes.
	 *
	 * @param string $tag The tag.
	 *
	 * @return bool True when it is kept.
	 */
	private function kept(string $tag): bool {
		$prefixes = (array)($this->keep['tagPrefixes'] ?? []);

		return array_filter($prefixes, static fn (string $prefix): bool => str_starts_with($tag, $prefix)) !== [];
	}//end kept()

	/**
	 * Mapped property entries, each kept name replaced by its stored entry (or dropped when none is stored).
	 *
	 * @param array<string,mixed> $stored The stored object.
	 * @param array<string,mixed> $fields The mapped fields.
	 *
	 * @return array<string,mixed> The fields with the property entries to write.
	 */
	private function keepProperties(array $stored, array $fields): array {
		$names = (array)($this->keep['properties'] ?? []);
		if ($names === [] || isset($fields['properties']) === false) {
			return $fields;
		}

		$mapped = array_filter((array)$fields['properties'], static fn (mixed $entry): bool => in_array(($entry['name'] ?? null), $names, true) === false);
		$kept   = array_filter(
			(array)($stored['properties'] ?? []),
			static fn (mixed $entry): bool => is_array($entry) === true && in_array(($entry['name'] ?? null), $names, true) === true
		);
		$fields['properties'] = [...array_values($mapped), ...array_values($kept)];

		return $fields;
	}//end keepProperties()
}//end class
