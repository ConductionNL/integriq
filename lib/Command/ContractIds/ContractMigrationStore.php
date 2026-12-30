<?php

/**
 * The reads and writes a contract-id migration makes: pages of objects, silent saves and the contracts of one synchronization.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Command
 * @package  OCA\Integriq\Command\ContractIds
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://github.com/ConductionNL/integriq
 *
 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Command\ContractIds;

use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SavePolicy;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Throwable;

/**
 * Engine reads and writes, without RBAC or multitenancy: a migration runs from occ, as nobody.
 *
 * @category Command
 * @package  OCA\Integriq\Command\ContractIds
 * @author   Conduction Development Team <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/integriq
 *
 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
 */
class ContractMigrationStore {

	/**
	 * Objects per page.
	 */
	public const PAGE = 200;

	/**
	 * Per synchronization slug, the ids its contracts may carry: the slug and, when it exists, the uuid.
	 *
	 * @var array<string, string[]>
	 */
	private array $syncIds = [];

	/**
	 * Constructor.
	 *
	 * @param OrObjectService                         $objects   OpenRegister's objects
	 * @param SynchronizationContractServiceInterface $contracts The contract store
	 */
	public function __construct(
		private readonly OrObjectService $objects,
		private readonly SynchronizationContractServiceInterface $contracts,
	) {
	}//end __construct()

	/**
	 * Every object of a register and schema, oldest first, read a page at a time.
	 *
	 * @param ObjectFindTarget $target The register and schema.
	 *
	 * @return iterable<ObjectEntity>
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	public function each(ObjectFindTarget $target): iterable {
		// Offset paging over created ASC stays stable: a save only removes fields, so no
		// object leaves or joins the listing, and a new object sorts after those read.
		$offset = 0;
		do {
			$page = $this->page(target: $target, offset: $offset);
			yield from $page;
			$offset += self::PAGE;
			$full    = (count($page) === self::PAGE);
		} while ($full === true);
	}//end each()

	/**
	 * The options of a silent save of one object.
	 *
	 * @param ObjectFindTarget $target The register and schema.
	 * @param string           $uuid   The object.
	 *
	 * @return ObjectSaveOptions
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	public function silentSave(ObjectFindTarget $target, string $uuid): ObjectSaveOptions {
		return new ObjectSaveOptions(target: $target, uuid: $uuid, policy: new SavePolicy(silent: true));
	}//end silentSave()

	/**
	 * Save an object as the given data, without RBAC or multitenancy.
	 *
	 * @param ObjectSaveOptions    $options Where and how: see silentSave().
	 * @param array<string, mixed> $data    The data to keep.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	public function save(ObjectSaveOptions $options, array $data): void {
		$this->objects->saveObject(object: $data, options: $options, _rbac: false, _multitenancy: false);
	}//end save()

	/**
	 * The contracts of one synchronization that target an object, each with its `uuid`.
	 *
	 * @param string $synchronization The synchronization slug.
	 * @param string $targetUuid      The object.
	 *
	 * @return list<array<string, mixed>>
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	public function contractsTargeting(string $synchronization, string $targetUuid): array {
		$ids   = $this->syncIds(synchronization: $synchronization);
		$found = [];
		foreach ($this->contracts->findAllObjects(filters: ['targetId' => $targetUuid]) as $contract) {
			$data = ($contract->getObject() ?? []);
			if (in_array((string)($data['synchronizationId'] ?? ''), $ids, true) === true) {
				$found[] = array_merge($data, ['uuid' => (string)$contract->getUuid()]);
			}
		}

		return $found;
	}//end contractsTargeting()

	/**
	 * The slug of a synchronization and, when the synchronization object exists, its uuid.
	 *
	 * @param string $synchronization The synchronization slug.
	 *
	 * @return string[]
	 */
	private function syncIds(string $synchronization): array {
		if (isset($this->syncIds[$synchronization]) === false) {
			$this->syncIds[$synchronization] = [$synchronization];
			try {
				$options = new ObjectFindOptions(register: 'integriq', schema: 'synchronization');
				$uuid    = (string)$this->objects->find(id: $synchronization, options: $options, _rbac: false)?->getUuid();
				if ($uuid !== '') {
					$this->syncIds[$synchronization][] = $uuid;
				}
			} catch (Throwable) {
				// Without the synchronization object, contracts carry its slug only.
			}
		}

		return $this->syncIds[$synchronization];
	}//end syncIds()

	/**
	 * One page of objects, oldest first.
	 *
	 * @param ObjectFindTarget $target The register and schema.
	 * @param int              $offset Where the page starts.
	 *
	 * @return list<ObjectEntity>
	 */
	private function page(ObjectFindTarget $target, int $offset): array {
		$filters = ['register' => $target->register, 'schema' => $target->schema];
		$result  = $this->objects->findAll(
			config: ['filters' => $filters, 'limit' => self::PAGE, 'offset' => $offset, 'sort' => ['created' => 'ASC']],
			_rbac: false,
			_multitenancy: false
		);

		return array_values(array_filter(($result['results'] ?? $result), static fn ($item): bool => $item instanceof ObjectEntity));
	}//end page()
}//end class
