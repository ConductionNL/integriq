<?php

/**
 * Integriq CaseIdFields: reads a dossiq case's properties and clears the ones that held outside ids.
 *
 * @category Service
 * @package  OCA\Integriq\Command\ContractIds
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
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Command\ContractIds;

/**
 * A case keeps its properties as a list of `{name, value}` entries.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
 */
abstract class CaseIdFields {

	/**
	 * The case without the named properties; everything else stays.
	 *
	 * @param array<string, mixed> $case  The case data.
	 * @param list<string>         $names The property names to drop.
	 *
	 * @return array<string, mixed> The case data.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	protected function withoutProperties(array $case, array $names): array {
		if (is_array($case['properties'] ?? null) === true) {
			$case['properties'] = array_values(
				array_filter(
					$case['properties'],
					static fn ($entry): bool => (is_array($entry) === false || in_array(($entry['name'] ?? null), $names, true) === false)
				)
			);
		}

		return $case;
	}//end withoutProperties()

	/**
	 * The given fields a contract holds no text in.
	 *
	 * @param array<string, mixed>  $contract The contract data.
	 * @param array<string, string> $fields   The value per contract field.
	 *
	 * @return array<string, string> The fields the contract lacks, with their values.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	protected function lacking(array $contract, array $fields): array {
		return array_filter(
			$fields,
			fn (string $field): bool => $this->text(value: ($contract[$field] ?? null)) === '',
			ARRAY_FILTER_USE_KEY
		);
	}//end lacking()

	/**
	 * The case's properties by name.
	 *
	 * @param array<string, mixed> $case The case data.
	 *
	 * @return array<string, mixed> Value per property name.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	protected function properties(array $case): array {
		$values = [];
		$entries = ($case['properties'] ?? []);
		if (is_array($entries) === false) {
			return $values;
		}

		foreach ($entries as $entry) {
			if (is_array($entry) === true && is_string($entry['name'] ?? null) === true) {
				$values[$entry['name']] = ($entry['value'] ?? null);
			}
		}

		return $values;
	}//end properties()

	/**
	 * A trimmed string, or '' for anything that is not a scalar.
	 *
	 * @param mixed $value The value.
	 *
	 * @return string The text.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	protected function text(mixed $value): string {
		if (is_scalar($value) === false) {
			return '';
		}

		return trim((string)$value);
	}//end text()
}//end class
