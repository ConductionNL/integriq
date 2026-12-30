<?php

/**
 * Integriq ContractLinks: which outside records a core object is linked to.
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
 * @spec openspec/changes/contract-links-read/specs/contract-links/spec.md#requirement-the-outside-links-of-a-core-object-are-read-from-its-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Throwable;

/**
 * Reads the synchronization contracts that link one core object to an outside record, joined
 * with the synchronization's name and its source, so an app can show the outside link without
 * storing it. A contract links the object in either direction: inbound the object is the
 * contract's `targetId` and the outside record its `originId`; outbound (a record integriq
 * published) the object is the `originId` and the outside record the `targetId`. This read does
 * not check the caller's rights on the object: a controller does that first.
 *
 * @spec openspec/changes/contract-links-read/specs/contract-links/spec.md#requirement-the-outside-links-of-a-core-object-are-read-from-its-contracts
 */
class ContractLinks {

	/**
	 * The register integriq keeps its synchronizations in.
	 */
	private const REGISTER = 'integriq';

	/**
	 * The most contracts one object is read with, per direction.
	 */
	private const LIMIT = 100;

	/**
	 * The contract field that holds the core object, per direction.
	 */
	private const OBJECT_FIELD = ['inbound' => 'targetId', 'outbound' => 'originId'];

	/**
	 * A uuid, the only form a core object id takes on a contract.
	 */
	private const UUID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i';

	/**
	 * Synchronizations and sources already read, by schema and id.
	 *
	 * @var array<string, array<string, array{id: string|null, data: array<string, mixed>}>>
	 */
	private array $named = [];

	/**
	 * Constructor.
	 *
	 * @param OrObjectService $objectService Reads contracts, synchronizations and sources.
	 */
	public function __construct(
		private readonly OrObjectService $objectService,
	) {
	}//end __construct()

	/**
	 * The outside links of one core object, one entry per contract that links it.
	 *
	 * @param string $targetId The core object's uuid.
	 *
	 * @return list<array<string, mixed>> Per contract: `direction` (`inbound` or `outbound`), `externalId` (the
	 *                                    outside record's id), `synchronization` and `source` (each `id` and
	 *                                    `name`), `originId`, `originKey` and `originUrl`; an empty list for an
	 *                                    object no contract links.
	 *
	 * @spec openspec/changes/contract-links-read/specs/contract-links/spec.md#requirement-the-outside-links-of-a-core-object-are-read-from-its-contracts
	 */
	public function forTarget(string $targetId): array {
		$links = [];
		if (trim($targetId) === '') {
			return $links;
		}

		foreach (self::OBJECT_FIELD as $direction => $field) {
			foreach ($this->contracts(field: $field, uuid: $targetId) as $contract) {
				$links[] = $this->entry(direction: $direction, data: ($contract->getObject() ?? []));
			}
		}

		return $links;
	}//end forTarget()

	/**
	 * The core objects the contracts holding one outside key link, as uuids. Which end of a
	 * contract is the core object depends on its direction, so both ends are given when they
	 * read as a uuid; the caller keeps the ones it may read.
	 *
	 * @param string $key The outside key, for example a Jira issue key such as CON-1845.
	 *
	 * @return list<string> The uuids, each once; empty for a key no contract holds.
	 *
	 * @spec openspec/changes/contract-key-lookup/specs/contract-links/spec.md#requirement-a-core-object-is-found-by-the-outside-key-its-contract-holds
	 */
	public function objectsForKey(string $key): array {
		$uuids = [];
		if (trim($key) === '') {
			return $uuids;
		}

		foreach ($this->contracts(field: 'originKey', uuid: trim($key)) as $contract) {
			foreach ($this->uuidEnds(data: ($contract->getObject() ?? [])) as $uuid) {
				$uuids[$uuid] = true;
			}
		}

		return array_keys($uuids);
	}//end objectsForKey()

	/**
	 * The ends of one contract that read as a uuid.
	 *
	 * @param array<string, mixed> $data The contract's data.
	 *
	 * @return list<string> The uuids.
	 */
	private function uuidEnds(array $data): array {
		$ends = [];
		foreach (self::OBJECT_FIELD as $field) {
			$candidate = $this->text(value: ($data[$field] ?? null));
			if ($candidate !== null && preg_match(self::UUID, $candidate) === 1) {
				$ends[] = $candidate;
			}
		}

		return $ends;
	}//end uuidEnds()

	/**
	 * One link from one contract.
	 *
	 * @param string               $direction `inbound` or `outbound`.
	 * @param array<string, mixed> $data      The contract's data.
	 *
	 * @return array<string, mixed> The link.
	 */
	private function entry(string $direction, array $data): array {
		$externalField = 'originId';
		if ($direction === 'outbound') {
			$externalField = 'targetId';
		}

		return array_merge(
			['direction' => $direction, 'externalId' => $this->text(value: ($data[$externalField] ?? null))],
			$this->system(syncId: (string)($data['synchronizationId'] ?? ($data['synchronization'] ?? ''))),
			[
				'originId' => $this->text(value: ($data['originId'] ?? null)),
				'originKey' => $this->text(value: ($data['originKey'] ?? null)),
				'originUrl' => $this->text(value: ($data['originUrl'] ?? null)),
			]
		);
	}//end entry()

	/**
	 * The synchronization of a contract and its source, each by id and name.
	 *
	 * @param string $syncId The contract's synchronization id or slug.
	 *
	 * @return array{synchronization: array{id: string|null, name: string|null}, source: array{id: string|null, name: string|null}}
	 */
	private function system(string $syncId): array {
		$synchronization = $this->named(schema: 'synchronization', id: $syncId);
		$source = $this->named(schema: 'source', id: (string)($synchronization['data']['sourceId'] ?? ''));

		return [
			'synchronization' => ['id' => $synchronization['id'], 'name' => $this->text(value: ($synchronization['data']['name'] ?? null))],
			'source' => ['id' => $source['id'], 'name' => $this->text(value: ($source['data']['name'] ?? null))],
		];
	}//end system()

	/**
	 * The contracts whose given field holds the object.
	 *
	 * @param string $field `targetId`, `originId` or `originKey`.
	 * @param string $uuid  The value the field holds: the core object's uuid, or the outside key.
	 *
	 * @return ObjectEntity[] The contracts.
	 */
	private function contracts(string $field, string $uuid): array {
		$result = $this->objectService->findAll(
			config: [
				'filters' => ['register' => self::REGISTER, 'schema' => 'synchronization_contract', $field => $uuid],
				'limit' => self::LIMIT,
			],
			// Engine bookkeeping: the caller's right to the object is checked before this read.
			_rbac: false,
			_multitenancy: false
		);

		return array_values(array_filter(($result['results'] ?? $result), static fn ($item): bool => $item instanceof ObjectEntity));
	}//end contracts()

	/**
	 * A synchronization or source by id, read once per request: its uuid (else the id given) and data.
	 *
	 * @param string $schema `synchronization` or `source`.
	 * @param string $id     The uuid or slug.
	 *
	 * @return array{id: string|null, data: array<string, mixed>} The id and data; empty data when it is gone.
	 */
	private function named(string $schema, string $id): array {
		if (isset($this->named[$schema][$id]) === false) {
			$found = null;
			if ($id !== '') {
				try {
					$found = $this->objectService->find(id: $id, options: new ObjectFindOptions(register: self::REGISTER, schema: $schema), _rbac: false);
				} catch (Throwable) {
					// A synchronization or source that is gone leaves the link without its name.
					$found = null;
				}
			}

			$this->named[$schema][$id] = ['id' => ($found?->getUuid() ?? $this->text(value: $id)), 'data' => ($found?->getObject() ?? [])];
		}

		return $this->named[$schema][$id];
	}//end named()

	/**
	 * A non-empty string, else null.
	 *
	 * @param mixed $value The stored value.
	 *
	 * @return string|null The text.
	 */
	private function text(mixed $value): ?string {
		if (is_scalar($value) === false) {
			return null;
		}

		$text = (string)$value;
		if ($text === '') {
			return null;
		}

		return $text;
	}//end text()
}//end class
