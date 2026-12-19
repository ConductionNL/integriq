<?php

/**
 * Finds which synced fields of a case changed between two versions of it.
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
 * Design D2 of issue-tracker-sync, case side: the fields that write back to the issue are the
 * case's title, description, status and the `labels` tracker property (REQ-ITS-005). The case is
 * found by its external reference, `<adapter>:<owner>/<name>#<number>`.
 *
 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
 */
final class CaseChangeDetector {
	/**
	 * Case fields that write back, by their case name.
	 */
	private const FIELDS = ['title', 'description', 'status'];

	/**
	 * The change to write back, or null when the case is not a synced issue in scope or nothing
	 * that writes back changed.
	 *
	 * @param IssueSyncConfig      $config The sync configuration.
	 * @param array<string, mixed> $before The case before the update.
	 * @param array<string, mixed> $after  The case after the update.
	 *
	 * @return array{repository: string, number: int, changed: array<string, mixed>}|null The change.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function detect(IssueSyncConfig $config, array $before, array $after): ?array {
		$issue = $this->issueFor(config: $config, reference: ($after[IssueCaseMapper::REFERENCE_PROPERTY] ?? null));
		if ($issue === null) {
			return null;
		}

		$changed = array_diff_assoc(self::syncedValues(case: $after), self::syncedValues(case: $before));
		if ($changed === []) {
			return null;
		}

		return $issue + ['changed' => $changed];
	}//end detect()

	/**
	 * The repository and number of a reference of this adapter in scope, else null.
	 *
	 * @param IssueSyncConfig $config    The sync configuration.
	 * @param mixed           $reference The case's external reference.
	 *
	 * @return array{repository: string, number: int}|null The issue.
	 *
	 * @spec openspec/changes/issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function issueFor(IssueSyncConfig $config, mixed $reference): ?array {
		$match = [];
		if (is_string($reference) === false
			|| preg_match('/^([a-z]+):([^#\s]+\/[^#\s]+)#([1-9][0-9]*)$/', $reference, $match) !== 1
			|| $match[1] !== $config->adapter
			|| $config->inScope(repository: $match[2]) === false
		) {
			return null;
		}

		return ['repository' => $match[2], 'number' => (int) $match[3]];
	}//end issueOf()

	/**
	 * The values that write back, as strings so two versions compare field by field.
	 *
	 * @param array<string, mixed> $case The case.
	 *
	 * @return array<string, string> The values.
	 */
	private static function syncedValues(array $case): array {
		$values = [];
		foreach (self::FIELDS as $field) {
			$values[$field] = self::scalar(value: ($case[$field] ?? ''));
		}

		$values['labels'] = self::labelsOf(properties: ($case['properties'] ?? []));

		return $values;
	}//end syncedValues()

	/**
	 * The `labels` tracker property, as stored: a JSON list.
	 *
	 * @param mixed $properties The case's properties entries.
	 *
	 * @return string The JSON list, or an empty string when the case has none.
	 */
	private static function labelsOf(mixed $properties): string {
		foreach ((array) $properties as $entry) {
			if (is_array($entry) === true && ($entry['name'] ?? null) === 'labels') {
				return self::scalar(value: ($entry['value'] ?? ''));
			}
		}

		return '';
	}//end labelsOf()

	/**
	 * A scalar as a string; anything else as an empty string.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string The string.
	 */
	private static function scalar(mixed $value): string {
		if (is_scalar($value) === false) {
			return '';
		}

		return (string) $value;
	}//end scalar()
}//end class
