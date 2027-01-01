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
	 * The mapping functions this runtime backs, each named after its method.
	 *
	 * @var list<string>
	 */
	public const FUNCTIONS = ['contractLinks', 'contractExternalId', 'contractObjectId'];

	/**
	 * The synchronization ids already resolved, by the reference a template named.
	 *
	 * @var array<string, list<string>>
	 */
	private array $resolved = [];

	/**
	 * Constructor.
	 *
	 * A contract stores its synchronization by uuid, while a template names it by
	 * slug (`'github-issues'`), so a slug is resolved to the uuid before contracts
	 * are read. The resolver is called once per reference, only when needed.
	 *
	 * @param SynchronizationContractServiceInterface $contracts       Reads contracts in system context.
	 * @param (\Closure(string): string)|null         $synchronization The uuid of the synchronization a slug or id names, '' when none.
	 */
	public function __construct(
		private readonly SynchronizationContractServiceInterface $contracts,
		private readonly ?\Closure $synchronization = null,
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
	 * The outside record's id an object is linked to in one synchronization, in either direction.
	 *
	 * Inbound the object is the contract's target and the outside id its `originId`; outbound
	 * (the object was published) the object is the origin and the outside id the `targetId`.
	 * `{% set _ref = contractExternalId(case.uuid, 'github-issues') %}`.
	 *
	 * @param string $objectId          The object's uuid.
	 * @param string $synchronizationId The synchronization's slug.
	 *
	 * @return string The outside id, '' when no contract links the object.
	 *
	 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-github-cases-hold-no-github-ids
	 */
	public function contractExternalId(string $objectId, string $synchronizationId): string {
		return $this->counterpart(
			lookup: ['id' => $objectId, 'synchronizationId' => $synchronizationId],
			sides: ['targetId' => 'originId', 'originId' => 'targetId']
		);
	}//end contractExternalId()

	/**
	 * The object an outside record's id is linked to in one synchronization, in either direction.
	 *
	 * The inverse of contractExternalId(): inbound the outside id is the `originId` and the object
	 * the `targetId`; outbound the outside id is the `targetId` and the object the `originId`.
	 *
	 * @param string $externalId        The outside record's id.
	 * @param string $synchronizationId The synchronization's slug.
	 *
	 * @return string The object's uuid, '' when no contract links the outside id.
	 *
	 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-github-cases-hold-no-github-ids
	 */
	public function contractObjectId(string $externalId, string $synchronizationId): string {
		return $this->counterpart(
			lookup: ['id' => $externalId, 'synchronizationId' => $synchronizationId],
			sides: ['originId' => 'targetId', 'targetId' => 'originId']
		);
	}//end contractObjectId()

	/**
	 * The first non-empty value on the other side of a contract that holds the id, trying each side in turn.
	 *
	 * @param array{id: string, synchronizationId: string} $lookup The id to look up and the synchronization's slug.
	 * @param array<string, string>                        $sides  The field holding the id, mapped to the field read back.
	 *
	 * @return string The value, '' when none.
	 */
	private function counterpart(array $lookup, array $sides): string {
		$id = trim($lookup['id']);
		if ($id === '' || trim($lookup['synchronizationId']) === '') {
			return '';
		}

		foreach ($this->synchronizationIds(reference: trim($lookup['synchronizationId'])) as $synchronizationId) {
			$value = $this->firstSide(lookup: ['id' => $id, 'synchronizationId' => $synchronizationId], sides: $sides);
			if ($value !== '') {
				return $value;
			}
		}

		return '';
	}//end counterpart()

	/**
	 * The first non-empty value on the other side of a contract of one synchronization, trying each side in turn.
	 *
	 * @param array{id: string, synchronizationId: string} $lookup The id to look up and the synchronization id a contract stores.
	 * @param array<string, string>                        $sides  The field holding the id, mapped to the field read back.
	 *
	 * @return string The value, '' when none.
	 */
	private function firstSide(array $lookup, array $sides): string {
		foreach ($sides as $held => $read) {
			$value = $this->readBack(filters: [$held => $lookup['id'], 'synchronizationId' => $lookup['synchronizationId']], read: $read);
			if ($value !== '') {
				return $value;
			}
		}

		return '';
	}//end firstSide()

	/**
	 * The ids a contract may store for the synchronization a template names: the reference itself, then its uuid.
	 *
	 * @param string $reference The synchronization's slug or uuid, as the template wrote it.
	 *
	 * @return list<string> The reference, followed by the uuid it resolves to when that differs.
	 */
	private function synchronizationIds(string $reference): array {
		if (isset($this->resolved[$reference]) === true) {
			return $this->resolved[$reference];
		}

		$ids = [$reference];
		if ($this->synchronization !== null) {
			$uuid = trim(($this->synchronization)($reference));
			if ($uuid !== '' && $uuid !== $reference) {
				$ids[] = $uuid;
			}
		}

		$this->resolved[$reference] = $ids;
		return $ids;
	}//end synchronizationIds()

	/**
	 * The first non-empty value of one field on the contracts the filters find in their synchronization.
	 *
	 * @param array<string, string> $filters The contract filters, with `synchronizationId`.
	 * @param string                $read    The field read back.
	 *
	 * @return string The value, '' when none.
	 */
	private function readBack(array $filters, string $read): string {
		foreach ($this->contracts->findAllObjects(filters: $filters) as $contract) {
			$data  = $contract->jsonSerialize();
			$value = trim((string)($data[$read] ?? ''));
			if ($value !== '' && (string)($data['synchronizationId'] ?? '') === $filters['synchronizationId']) {
				return $value;
			}
		}

		return '';
	}//end readBack()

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
