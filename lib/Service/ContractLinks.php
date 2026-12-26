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
 * Reads the synchronization contracts whose target is one core object, joined with
 * the synchronization's name and its source, so an app can show the outside link
 * without storing it. This read does not check the caller's rights on the object:
 * a controller does that first.
 *
 * @spec openspec/changes/contract-links-read/specs/contract-links/spec.md#requirement-the-outside-links-of-a-core-object-are-read-from-its-contracts
 */
class ContractLinks {

	/**
	 * The register integriq keeps its synchronizations in.
	 */
	private const REGISTER = 'integriq';

	/**
	 * The most contracts one object is read with.
	 */
	private const LIMIT = 100;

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
	 * The outside links of one core object, one entry per contract that targets it.
	 *
	 * @param string $targetId The core object's uuid.
	 *
	 * @return list<array<string, mixed>> Per contract: `synchronization` and `source` (each `id` and `name`),
	 *                                    `originId`, `originKey` and `originUrl`; an empty list for an object
	 *                                    no contract targets.
	 *
	 * @spec openspec/changes/contract-links-read/specs/contract-links/spec.md#requirement-the-outside-links-of-a-core-object-are-read-from-its-contracts
	 */
	public function forTarget(string $targetId): array {
		if (trim($targetId) === '') {
			return [];
		}

		$links = [];
		$synchronizations = [];
		$sources = [];
		foreach ($this->contracts(targetId: $targetId) as $contract) {
			$data = ($contract->getObject() ?? []);
			$syncId = (string)($data['synchronizationId'] ?? ($data['synchronization'] ?? ''));
			$synchronizations[$syncId] ??= $this->one(schema: 'synchronization', id: $syncId);
			$syncData = ($synchronizations[$syncId]?->getObject() ?? []);
			$sourceId = (string)($syncData['sourceId'] ?? '');
			$sources[$sourceId] ??= $this->one(schema: 'source', id: $sourceId);
			$sourceData = ($sources[$sourceId]?->getObject() ?? []);

			$links[] = [
				'synchronization' => [
					'id' => ($synchronizations[$syncId]?->getUuid() ?? $this->text(value: $syncId)),
					'name' => $this->text(value: ($syncData['name'] ?? null)),
				],
				'source' => [
					'id' => ($sources[$sourceId]?->getUuid() ?? $this->text(value: $sourceId)),
					'name' => $this->text(value: ($sourceData['name'] ?? null)),
				],
				'originId' => $this->text(value: ($data['originId'] ?? null)),
				'originKey' => $this->text(value: ($data['originKey'] ?? null)),
				'originUrl' => $this->text(value: ($data['originUrl'] ?? null)),
			];
		}//end foreach

		return $links;
	}//end forTarget()

	/**
	 * The contracts that target one object.
	 *
	 * @param string $targetId The core object's uuid.
	 *
	 * @return ObjectEntity[] The contracts.
	 */
	private function contracts(string $targetId): array {
		$result = $this->objectService->findAll(
			config: [
				'filters' => ['register' => self::REGISTER, 'schema' => 'synchronization_contract', 'targetId' => $targetId],
				'limit' => self::LIMIT,
			],
			// Engine bookkeeping: the caller's right to the target is checked before this read.
			_rbac: false,
			_multitenancy: false
		);

		return array_values(array_filter(($result['results'] ?? $result), static fn ($item): bool => $item instanceof ObjectEntity));
	}//end contracts()

	/**
	 * One object of a schema by uuid, or null.
	 *
	 * @param string $schema The schema slug.
	 * @param string $id     The uuid.
	 *
	 * @return ObjectEntity|null The object.
	 */
	private function one(string $schema, string $id): ?ObjectEntity {
		if ($id === '') {
			return null;
		}

		try {
			return $this->objectService->find(id: $id, options: new ObjectFindOptions(register: self::REGISTER, schema: $schema), _rbac: false);
		} catch (Throwable) {
			// A synchronization or source that is gone leaves the link without its name.
			return null;
		}
	}//end one()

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
