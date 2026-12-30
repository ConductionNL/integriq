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
final class CaseGitHubIds extends CaseIdFields {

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
		if (preg_match(self::REFERENCE_PATTERN, $this->reference(case: $case, properties: $properties), $match) !== 1) {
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

		return ['reference' => $match[0], 'key' => $repository . '#' . $match[2], 'url' => $url];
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

		return $this->withoutProperties(case: $case, names: self::PROPERTIES);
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
		return $this->lacking(contract: $contract, fields: ['originKey' => $ids['key'], 'originUrl' => $ids['url']]);
	}//end contractUpdate()

	/**
	 * The case's reference in lower case: `externalReference`, else the `externeSleutel` property.
	 *
	 * @param array<string, mixed> $case       The case data.
	 * @param array<string, mixed> $properties The case's properties by name.
	 *
	 * @return string The reference, '' when the case holds none.
	 */
	private function reference(array $case, array $properties): string {
		$reference = strtolower($this->text(value: ($case[self::FIELD] ?? null)));
		if ($reference === '') {
			$reference = strtolower($this->text(value: ($properties['externeSleutel'] ?? null)));
		}

		return $reference;
	}//end reference()
}//end class
