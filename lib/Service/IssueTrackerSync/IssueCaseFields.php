<?php

/**
 * The synced fields of an issue-case pair, read from either side in one shape.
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
 * Title, body and labels are the fields both directions carry, so they are the ones whose hashes
 * are compared (design D2). The issue's names are used on both sides: the case's `description` is
 * `body`, and its `labels` tracker property (a JSON list) is `labels`. Pure.
 *
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
 */
final class IssueCaseFields {

	/**
	 * The synced values an issue carries.
	 *
	 * @param TrackerIssue $issue The issue.
	 *
	 * @return array{title: string, body: string, labels: list<string>} The values.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
	 */
	public function ofIssue(TrackerIssue $issue): array {
		return ['title' => $issue->title, 'body' => $issue->body, 'labels' => self::labels(list: $issue->labels)];
	}//end ofIssue()

	/**
	 * The synced values a stored case carries.
	 *
	 * @param array<string, mixed> $stored The case as the store returns it.
	 *
	 * @return array{title: string, body: string, labels: list<string>} The values.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
	 */
	public function ofCase(array $stored): array {
		$labels = json_decode((string) self::property(properties: ($stored['properties'] ?? []), name: 'labels'), true);

		return [
			'title' => (string) ($stored['title'] ?? ''),
			'body' => (string) ($stored['description'] ?? ''),
			'labels' => self::labels(list: (array) $labels),
		];
	}//end ofCase()

	/**
	 * Put a case-side value back into the mapped case fields, so the issue's value does not overwrite it.
	 *
	 * @param array<string, mixed> $fields The mapped case fields.
	 * @param array{field: string, value: mixed} $kept   The field (issue name) and the case's value.
	 *
	 * @return array<string, mixed> The fields with the case's value.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-later-write-wins-per-field-and-the-loser-is-kept-req-its-006
	 */
	public function keep(array $fields, array $kept): array {
		if ($kept['field'] === 'labels') {
			$entry = ['name' => 'labels', 'value' => (string) json_encode($kept['value'])];
			$fields['properties'] = self::withProperty(properties: (array) ($fields['properties'] ?? []), entry: $entry);
			return $fields;
		}

		$name          = ['title' => 'title', 'body' => 'description'][$kept['field']] ?? $kept['field'];
		$fields[$name] = $kept['value'];

		return $fields;
	}//end keep()

	/**
	 * Whether saving the mapped fields would change nothing on the stored case: the echo of a
	 * synced write, or an event that touched nothing the case carries.
	 *
	 * @param array<string, mixed> $stored The stored case.
	 * @param array<string, mixed> $fields The mapped case fields.
	 *
	 * @return boolean True when nothing differs.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-the-sync-never-answers-its-own-writes-req-its-007
	 */
	public function unchanged(array $stored, array $fields): bool {
		foreach (['title', 'description', 'caseType', IssueCaseMapper::REFERENCE_PROPERTY] as $name) {
			if ((string) ($stored[$name] ?? '') !== (string) ($fields[$name] ?? '')) {
				return false;
			}
		}

		foreach (IssueCaseMapper::TRACKER_PROPERTIES as $name) {
			$value = self::property(properties: ($stored['properties'] ?? []), name: $name);
			if ($value !== self::property(properties: ($fields['properties'] ?? []), name: $name)) {
				return false;
			}
		}

		return true;
	}//end unchanged()

	/**
	 * A named property's value from a case's property list.
	 *
	 * @param mixed  $properties The list of `{name, value}` entries.
	 * @param string $name       The property name.
	 *
	 * @return string|null The value, or null when absent.
	 */
	private static function property(mixed $properties, string $name): ?string {
		foreach ((array) $properties as $entry) {
			if (is_array($entry) === true && ($entry['name'] ?? null) === $name) {
				return (string) ($entry['value'] ?? '');
			}
		}

		return null;
	}//end property()

	/**
	 * The property list with one entry's value replaced (or added).
	 *
	 * @param array<int, mixed>                 $properties The list.
	 * @param array{name: string, value: string} $entry      The entry.
	 *
	 * @return array<int, mixed> The list.
	 */
	private static function withProperty(array $properties, array $entry): array {
		foreach ($properties as $index => $current) {
			if (is_array($current) === true && ($current['name'] ?? null) === $entry['name']) {
				$properties[$index]['value'] = $entry['value'];
				return $properties;
			}
		}

		$properties[] = $entry;

		return $properties;
	}//end withProperty()

	/**
	 * A label list as plain strings, in order.
	 *
	 * @param array<int|string, mixed> $list The labels.
	 *
	 * @return list<string> The labels.
	 */
	private static function labels(array $list): array {
		return array_values(array_map('strval', array_filter($list, 'is_scalar')));
	}//end labels()
}//end class
