<?php

/**
 * Integriq MappingContractRuntime.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * Backs the `contractLinks()` mapping function: the outside records an object is linked to,
 * read from the synchronization contracts whose target it is, so a mapping finds an outside id
 * (a Jira key, an issue address) on the contract instead of on the object.
 *
 * @category Twig
 * @package  OCA\Integriq\Twig
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://github.com/ConductionNL/integriq
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-a-synced-jira-issues-ids-live-on-its-contract-not-on-its-case
 */

declare(strict_types=1);

namespace OCA\Integriq\Twig;

use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use Twig\Extension\RuntimeExtensionInterface;

/**
 * The contract read a mapping template calls as `contractLinks()`.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-a-synced-jira-issues-ids-live-on-its-contract-not-on-its-case
 */
class MappingContractRuntime implements RuntimeExtensionInterface {

	/**
	 * Constructor.
	 *
	 * @param SynchronizationContractServiceInterface $contracts Reads contracts in system context.
	 */
	public function __construct(
		private readonly SynchronizationContractServiceInterface $contracts,
	) {
	}//end __construct()

	/**
	 * One entry per synchronization contract whose target the object is.
	 *
	 * `{% for _c in contractLinks(case.uuid) %}{{ _c.originKey }}{% endfor %}`.
	 *
	 * @param string $targetId The object's uuid.
	 *
	 * @return list<array{synchronizationId: string, originId: string, originKey: string, originUrl: string}> The links; empty for a blank uuid.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-a-synced-jira-issues-ids-live-on-its-contract-not-on-its-case
	 */
	public function contractLinks(string $targetId): array {
		if (trim($targetId) === '') {
			return [];
		}

		return array_map(
			static fn ($contract): array => self::link(data: $contract->jsonSerialize()),
			$this->contracts->findAllObjects(filters: ['targetId' => $targetId])
		);
	}//end contractLinks()

	/**
	 * The link one contract gives.
	 *
	 * @param array<string, mixed> $data The contract's data.
	 *
	 * @return array{synchronizationId: string, originId: string, originKey: string, originUrl: string} The link.
	 */
	private static function link(array $data): array {
		return [
			'synchronizationId' => (string)($data['synchronizationId'] ?? ''),
			'originId' => (string)($data['originId'] ?? ''),
			'originKey' => (string)($data['originKey'] ?? ''),
			'originUrl' => (string)($data['originUrl'] ?? ''),
		];
	}//end link()
}//end class
