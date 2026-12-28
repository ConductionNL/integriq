<?php

/**
 * Integriq CaseJiraIds: the Jira ids a dossiq case carried before they moved to its contract.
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
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

/**
 * Reads the Jira ids off a case's data, and gives the case data without them.
 *
 * A case counts as a Jira case when `originSystem` is `jira-cloud` or its `externeSleutel`
 * property is a Jira issue key; a GitHub case also has `externeSleutel` (`owner/repo#n`) and is
 * left alone.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 */
final class CaseJiraIds {

	/**
	 * The top-level case fields the Jira package wrote.
	 */
	public const FIELDS = ['originSystem', 'originIdentifier'];

	/**
	 * The case properties the Jira package wrote.
	 */
	public const PROPERTIES = ['externeSleutel', 'issueUrl'];

	/**
	 * A Jira issue key.
	 */
	public const KEY_PATTERN = '/^[A-Z][A-Z0-9_]*-[1-9][0-9]*$/';

	/**
	 * The Jira ids of a case.
	 *
	 * @param array<string, mixed> $case The case data.
	 *
	 * @return array{key: string, url: string}|null The issue key and browse address, null for a case that is not a Jira case.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	public function idsOf(array $case): ?array {
		$properties = $this->properties(case: $case);
		$key = $this->text(value: ($properties['externeSleutel'] ?? null));
		if ($this->text(value: ($case['originSystem'] ?? null)) === 'jira-cloud') {
			$key = $this->text(value: ($case['originIdentifier'] ?? null));
		}

		if (preg_match(self::KEY_PATTERN, $key) !== 1) {
			return null;
		}

		return ['key' => $key, 'url' => $this->text(value: ($properties['issueUrl'] ?? null))];
	}//end idsOf()

	/**
	 * The case data without its Jira fields and properties.
	 *
	 * @param array<string, mixed> $case The case data.
	 *
	 * @return array<string, mixed> The case data to save.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	public function cleared(array $case): array {
		foreach (self::FIELDS as $field) {
			unset($case[$field]);
		}

		if (is_array($case['properties'] ?? null) === true) {
			$case['properties'] = array_values(
				array_filter(
					$case['properties'],
					static fn ($entry): bool => (is_array($entry) === false || in_array(($entry['name'] ?? null), self::PROPERTIES, true) === false)
				)
			);
		}

		return $case;
	}//end cleared()

	/**
	 * What a contract still needs of the case's ids: the key and address it does not hold yet.
	 *
	 * @param array<string, mixed>            $contract The contract data.
	 * @param array{key: string, url: string} $ids      The case's Jira ids.
	 *
	 * @return array<string, string> `originKey` and/or `originUrl`; empty when the contract holds both.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	public function contractUpdate(array $contract, array $ids): array {
		$update = [];
		if ($this->text(value: ($contract['originKey'] ?? null)) === '') {
			$update['originKey'] = $ids['key'];
		}

		if ($this->text(value: ($contract['originUrl'] ?? null)) === '' && $ids['url'] !== '') {
			$update['originUrl'] = $ids['url'];
		}

		return $update;
	}//end contractUpdate()

	/**
	 * The case's properties by name.
	 *
	 * @param array<string, mixed> $case The case data.
	 *
	 * @return array<string, mixed> Value per property name.
	 */
	private function properties(array $case): array {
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
	 */
	private function text(mixed $value): string {
		if (is_scalar($value) === false) {
			return '';
		}

		return trim((string)$value);
	}//end text()
}//end class
