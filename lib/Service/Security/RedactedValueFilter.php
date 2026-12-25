<?php

/**
 * Leaves the values an export masked out of imported data.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Security
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Security;

/**
 * Removes every SensitiveFieldRegistry::PLACEHOLDER value, and every array that
 * held nothing but placeholders, at any depth. A list keeps its other items in order.
 *
 * @spec openspec/specs/configuration-export-import/spec.md#requirement-req-005--redact-source-credentials-from-exported-configurations
 */
final class RedactedValueFilter {

	/**
	 * The data without masked values.
	 *
	 * @param array $data The data.
	 *
	 * @return array The filtered copy.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#requirement-req-005--redact-source-credentials-from-exported-configurations
	 */
	public function filter(array $data): array {
		$kept = [];
		foreach ($data as $key => $value) {
			if ($this->isMasked(value: $value) === false) {
				$kept[$key] = $this->filtered(value: $value);
			}
		}

		if (array_is_list($data) === true) {
			return array_values($kept);
		}

		return $kept;
	}//end filter()

	/**
	 * A kept value, filtered in turn when it is a nested array.
	 *
	 * @param mixed $value The value.
	 *
	 * @return mixed The value, or its filtered copy.
	 *
	 * @spec openspec/specs/configuration-export-import/spec.md#requirement-req-005--redact-source-credentials-from-exported-configurations
	 */
	private function filtered(mixed $value): mixed {
		if (is_array($value) === true) {
			return $this->filter(data: $value);
		}

		return $value;
	}//end filtered()

	/**
	 * Whether a value is the redaction placeholder itself.
	 *
	 * @param mixed $value The value.
	 *
	 * @return boolean True only for the exact placeholder string.
	 *
	 * @spec openspec/changes/archive/2026-11-24-automation-integration-regression-tests/specs/integration-regression-tests/spec.md#requirement-a-test-case-can-be-recorded-from-a-traced-execution-req-irt-002
	 */
	public static function isPlaceholder(mixed $value): bool {
		return $value === SensitiveFieldRegistry::PLACEHOLDER;

	}//end isPlaceholder()

	/**
	 * Whether a value is the placeholder, or a non-empty array of only masked values.
	 *
	 * @param mixed $value The value.
	 *
	 * @return boolean
	 */
	private function isMasked(mixed $value): bool {
		if ($value === SensitiveFieldRegistry::PLACEHOLDER) {
			return true;
		}

		if (is_array($value) === false || $value === []) {
			return false;
		}

		foreach ($value as $inner) {
			if ($this->isMasked(value: $inner) === false) {
				return false;
			}
		}

		return true;
	}//end isMasked()
}//end class
