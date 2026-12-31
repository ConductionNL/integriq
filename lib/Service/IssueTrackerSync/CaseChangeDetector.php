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
 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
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
	 * @param IssueSyncConfig                                                    $config   The sync configuration.
	 * @param array{before: array<string, mixed>, after: array<string, mixed>} $versions The case before and after the update.
	 *
	 * @return array{repository: string, number: int, changed: array<string, mixed>}|null The change.
	 *
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function detect(IssueSyncConfig $config, array $versions): ?array {
		$issue   = $this->issueFor(config: $config, reference: self::referenceOf(record: $versions['after']));
		$changed = array_diff_assoc(self::syncedValues(record: $versions['after']), self::syncedValues(record: $versions['before']));
		if ($issue === null || $changed === []) {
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
	 * @spec openspec/changes/archive/2026-12-20-issue-tracker-sync/specs/issue-tracker-sync/spec.md#requirement-case-changes-write-back-to-the-issue-req-its-005
	 */
	public function issueFor(IssueSyncConfig $config, mixed $reference): ?array {
		$parsed = self::parseReference(reference: $reference);
		if ($parsed === null || $parsed['adapter'] !== $config->adapter || $config->inScope(repository: $parsed['repository']) === false) {
			return null;
		}

		return ['repository' => $parsed['repository'], 'number' => $parsed['number']];
	}//end issueFor()

	/**
	 * The case's external reference, or null when it has none.
	 *
	 * @param array<string, mixed> $record The case.
	 *
	 * @return mixed The reference.
	 */
	private static function referenceOf(array $record): mixed {
		return $record[IssueCaseMapper::REFERENCE_PROPERTY] ?? null;
	}//end referenceOf()

	/**
	 * The parts of an `adapter:owner/name#n` reference, else null.
	 *
	 * @param mixed $reference The case's external reference.
	 *
	 * @return array{adapter: string, repository: string, number: int}|null The parts.
	 */
	private static function parseReference(mixed $reference): ?array {
		$match = [];
		if (is_string($reference) === false || preg_match('/^([a-z]+):([^#\s]+\/[^#\s]+)#([1-9][0-9]*)$/', $reference, $match) !== 1) {
			return null;
		}

		return ['adapter' => $match[1], 'repository' => $match[2], 'number' => (int) $match[3]];
	}//end parseReference()

	/**
	 * The values that write back, as strings so two versions compare field by field.
	 *
	 * @param array<string, mixed> $record The case.
	 *
	 * @return array<string, string> The values.
	 */
	private static function syncedValues(array $record): array {
		$values = [];
		foreach (self::FIELDS as $field) {
			$values[$field] = self::scalar(value: ($record[$field] ?? ''));
		}

		$values['labels'] = self::labelsOf(properties: ($record['properties'] ?? []));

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
