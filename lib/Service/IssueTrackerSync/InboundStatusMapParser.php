<?php

/**
 * Reads the inbound status map of the issue-tracker sync configuration.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @category Service
 * @package  OCA\Integriq\Service\IssueTrackerSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\IssueTrackerSync;

/**
 * Turns the configured `inboundStatusMap` into per case type `label:<name>` and
 * `state:<open|closed>` keys onto a status name, dropping anything else.
 *
 * @spec openspec/changes/conduction-issues-import/specs/issue-tracker-sync/spec.md#requirement-an-imported-issue-lands-in-the-case-status-its-tracker-state-maps-onto
 */
final class InboundStatusMapParser {

	/**
	 * The valid map: case types with at least one valid entry, keys in lower case, statuses trimmed.
	 *
	 * @param mixed $value The configured map.
	 *
	 * @return array<string, array<string, string>>
	 *
	 * @spec openspec/changes/conduction-issues-import/specs/issue-tracker-sync/spec.md#requirement-an-imported-issue-lands-in-the-case-status-its-tracker-state-maps-onto
	 */
	public function parse(mixed $value): array {
		$result = [];
		foreach ((array) $value as $caseType => $map) {
			$entries = $this->entries(map: $map);
			if (is_string($caseType) === true && $caseType !== '' && $entries !== []) {
				$result[$caseType] = $entries;
			}
		}

		return $result;
	}//end parse()

	/**
	 * The valid entries of one case type's map.
	 *
	 * @param mixed $map The case type's configured map.
	 *
	 * @return array<string, string>
	 */
	private function entries(mixed $map): array {
		$entries = [];
		foreach ((array) $map as $key => $status) {
			$key = strtolower((string) $key);
			if ($this->isKey(key: $key) === true && is_string($status) === true && trim($status) !== '') {
				$entries[$key] = trim($status);
			}
		}

		return $entries;
	}//end entries()

	/**
	 * Whether a key names a label or one of the two issue states.
	 *
	 * @param string $key The lower-cased key.
	 *
	 * @return boolean
	 */
	private function isKey(string $key): bool {
		return str_starts_with($key, 'label:') === true || in_array($key, ['state:open', 'state:closed'], true) === true;
	}//end isKey()
}//end class
