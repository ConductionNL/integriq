<?php

/**
 * Integriq CaseGitHubIds: reads and clears the GitHub ids a dossiq case carried before its contract held them.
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
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Command\ContractIds;

/**
 * A GitHub case carried `externalReference` (`github:owner/repo#n`) and the `externeSleutel`,
 * `repository`, `issueNummer` and `issueUrl` properties. Jira cases, whose `externeSleutel` is a
 * Jira key, are not GitHub cases here.
 *
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
 */
final class CaseGitHubIds {

	/**
	 * The case field that held the reference.
	 */
	public const FIELD = 'externalReference';

	/**
	 * The case properties that held the GitHub ids.
	 */
	public const PROPERTIES = ['externeSleutel', 'repository', 'issueNummer', 'issueUrl'];

	/**
	 * A GitHub issue reference: adapter, repository and number.
	 */
	public const REFERENCE_PATTERN = '~^github:([^#\s/]+/[^#\s/]+)#([1-9][0-9]*)$~';

	/**
	 * The case's GitHub ids, or null when it is no GitHub case.
	 *
	 * @param array<string, mixed> $case The case data.
	 *
	 * @return array{reference: string, key: string, url: string}|null The reference (the contract's
	 *     `originId`), the readable key `owner/repo#n` and the issue address.
	 *
	 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
	 */
	public function idsOf(array $case): ?array {
		$properties = $this->properties(case: $case);
		$reference = strtolower($this->text(value: ($case[self::FIELD] ?? null)));
		if ($reference === '') {
			$reference = strtolower($this->text(value: ($properties['externeSleutel'] ?? null)));
		}

		if (preg_match(self::REFERENCE_PATTERN, $reference, $match) !== 1) {
			return null;
		}

		$repository = $this->text(value: ($properties['repository'] ?? null));
		if (strtolower($repository) !== $match[1]) {
			$repository = $match[1];
		}

		$url = $this->text(value: ($properties['issueUrl'] ?? null));
		if ($url === '') {
			$url = 'https://github.com/' . $repository . '/issues/' . $match[2];
		}

		return ['reference' => $reference, 'key' => $repository . '#' . $match[2], 'url' => $url];
	}//end idsOf()

	/**
	 * The case without its GitHub ids; everything else stays.
	 *
	 * @param array<string, mixed> $case The case data.
	 *
	 * @return array<string, mixed> The case data.
	 *
	 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
	 */
	public function cleared(array $case): array {
		unset($case[self::FIELD]);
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
	 * What an inbound contract of the case lacks of the key and the address.
	 *
	 * @param array<string, mixed>                                $contract The contract data.
	 * @param array{reference: string, key: string, url: string} $ids      The case's ids.
	 *
	 * @return array<string, string> `originKey` and `originUrl`, each only when the contract holds none.
	 *
	 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
	 */
	public function contractUpdate(array $contract, array $ids): array {
		$update = [];
		if ($this->text(value: ($contract['originKey'] ?? null)) === '') {
			$update['originKey'] = $ids['key'];
		}

		if ($this->text(value: ($contract['originUrl'] ?? null)) === '') {
			$update['originUrl'] = $ids['url'];
		}

		return $update;
	}//end contractUpdate()

	/**
	 * The case's properties by name.
	 *
	 * @param array<string, mixed> $case The case data.
	 *
	 * @return array<string, mixed> The values.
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
	 * A scalar as trimmed text, '' otherwise.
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
