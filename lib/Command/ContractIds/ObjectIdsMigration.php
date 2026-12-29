<?php

/**
 * Integriq ObjectIdsMigration: the paging, silent saving and contract bookkeeping the external-id migrations share.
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
 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
 */

declare(strict_types=1);

namespace OCA\Integriq\Command\ContractIds;

use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SavePolicy;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Pages through the objects of one register and schema, oldest first, and hands each to one().
 * An object is saved silently, so no flow runs on it, and a dry run (apply false) counts only.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
 */
abstract class ObjectIdsMigration {

	/**
	 * Objects read per page.
	 */
	protected const PAGE = 200;

	/**
	 * The count raised for every object saved without its ids.
	 */
	protected const CLEARED = 'casesCleared';

	/**
	 * The log message of an object that kept its ids, followed by the reason.
	 */
	protected const KEPT = '[ObjectIdsMigration] An object kept its ids: ';

	/**
	 * Whether this run saves (false: a dry run).
	 *
	 * @var boolean
	 */
	protected bool $apply = false;

	/**
	 * The counts of this run.
	 *
	 * @var array<string, int>
	 */
	protected array $counts = [];

	/**
	 * Constructor.
	 *
	 * @param OrObjectService                         $objects   Reads and saves the objects.
	 * @param SynchronizationContractServiceInterface $contracts Reads, claims and updates contracts.
	 * @param LoggerInterface                         $logger    Records an object that could not be moved.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	public function __construct(
		protected readonly OrObjectService $objects,
		protected readonly SynchronizationContractServiceInterface $contracts,
		protected readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The register and schema being read.
	 *
	 * @return array{register: string, schema: string}
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	abstract protected function where(): array;

	/**
	 * One object.
	 *
	 * @param ObjectEntity $object The object.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	abstract protected function one(ObjectEntity $object): void;

	/**
	 * Every object of where(), page by page, each counted as scanned.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	protected function walk(): void {
		$offset = 0;
		do {
			$page = $this->page(offset: $offset);
			foreach ($page as $object) {
				$this->counts['scanned']++;
				$this->one(object: $object);
			}

			$offset += static::PAGE;
			$full    = (count($page) === static::PAGE);
		} while ($full === true);
	}//end walk()

	/**
	 * The contracts the filters find whose synchronizationId is one of the ids given.
	 *
	 * @param array<string, string> $filters The contract filters.
	 * @param list<string>          $syncIds The synchronization ids to keep.
	 *
	 * @return list<array<string, mixed>> Each contract's data with its `uuid`.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	protected function contractsMatching(array $filters, array $syncIds): array {
		$found = [];
		foreach ($this->contracts->findAllObjects(filters: $filters) as $contract) {
			$data = ($contract->getObject() ?? []);
			if (in_array((string)($data['synchronizationId'] ?? ''), $syncIds, true) === true) {
				$found[] = array_merge($data, ['uuid' => (string)$contract->getUuid()]);
			}
		}

		return $found;
	}//end contractsMatching()

	/**
	 * Give a contract the fields it lacks on an apply, and count it when it lacks any.
	 *
	 * @param array<string, mixed>  $contract The contract data with its `uuid`.
	 * @param array<string, string> $update   The fields it lacks.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	protected function updateContract(array $contract, array $update): void {
		if ($update !== [] && $this->apply === true) {
			$this->contracts->updateFromArray(id: (string)$contract['uuid'], object: $update);
		}

		$this->counts['contractsUpdated'] += (int)($update !== []);
	}//end updateContract()

	/**
	 * Claim a new contract on an apply, and count it.
	 *
	 * @param array<string, mixed> $contract The contract, with its `originId` and `synchronizationId`.
	 * @param string               $owner    What the contract's target is, for the error: `case` or `object`.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the outside record's contract exists for another object.
	 *
	 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
	 */
	protected function claimNew(array $contract, string $owner): void {
		if ($this->apply === true && $this->contracts->claim(contract: $contract) === null) {
			throw new RuntimeException(
				'Issue ' . $contract['originId'] . ' already has a ' . $contract['synchronizationId'] . ' contract for another ' . $owner . '.'
			);
		}

		$this->counts['contractsCreated']++;
	}//end claimNew()

	/**
	 * Save an object without its ids on an apply, and count it as cleared.
	 *
	 * @param string               $uuid The object uuid.
	 * @param array<string, mixed> $data The object data without its ids.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	protected function clear(string $uuid, array $data): void {
		if ($this->apply === true) {
			$this->save(uuid: $uuid, data: $data);
		}

		$this->counts[static::CLEARED]++;
	}//end clear()

	/**
	 * Count and log an object that kept its ids.
	 *
	 * @param Throwable            $exception Why it kept them.
	 * @param array<string, mixed> $object    The log context naming the object.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	protected function failed(Throwable $exception, array $object): void {
		$this->counts['failed']++;
		$this->logger->error(static::KEPT . $exception->getMessage(), array_merge($object, ['exception' => $exception]));
	}//end failed()

	/**
	 * One page of objects, oldest first.
	 *
	 * @param integer $offset The first row.
	 *
	 * @return list<ObjectEntity> The objects.
	 */
	private function page(int $offset): array {
		$result = $this->objects->findAll(
			config: ['filters' => $this->where(), 'limit' => static::PAGE, 'offset' => $offset, 'sort' => ['created' => 'ASC']],
			_rbac: false,
			_multitenancy: false
		);

		return array_values(array_filter(($result['results'] ?? $result), static fn ($item): bool => $item instanceof ObjectEntity));
	}//end page()

	/**
	 * Save an object silently: no event, so no flow starts on it.
	 *
	 * @param string               $uuid The object uuid.
	 * @param array<string, mixed> $data The object data.
	 *
	 * @return void
	 */
	private function save(string $uuid, array $data): void {
		$where = $this->where();
		$this->objects->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: $where['register'], schema: $where['schema']),
				uuid: $uuid,
				policy: new SavePolicy(silent: true)
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end save()
}//end class
