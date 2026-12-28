<?php

/**
 * Integriq CrmJiraIdsMigration: moves the Jira ids of existing pipelinq leads and tickets onto their contracts.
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
 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SavePolicy;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Pages through every pipelinq lead and ticket. One that still holds a Jira key (`externalSystem`
 * `jira`) hands the key, and the browse address when a site is given, to its `crm-issues` contract
 * (where the contract does not hold them yet) and is then saved without `externalSystem` and
 * `externalKey`, silently, so no flow runs. One without such a contract keeps its fields and is
 * counted. A dry run only counts.
 *
 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
 */
class CrmJiraIdsMigration {

	/**
	 * The synchronization of Jira CRM issues to leads and tickets.
	 */
	public const SYNCHRONIZATION = 'crm-issues';

	/**
	 * The pipelinq schemas that held the Jira fields.
	 */
	public const SCHEMAS = ['lead', 'ticket'];

	/**
	 * Objects read per page.
	 */
	private const PAGE = 200;

	/**
	 * Whether this run saves (false: a dry run).
	 *
	 * @var boolean
	 */
	private bool $apply = false;

	/**
	 * The Jira site address of this run.
	 *
	 * @var string
	 */
	private string $site = '';

	/**
	 * The schema being read.
	 *
	 * @var string
	 */
	private string $current = '';

	/**
	 * The counts of this run.
	 *
	 * @var array<string, int>
	 */
	private array $counts = [];

	/**
	 * Constructor.
	 *
	 * @param OrObjectService                         $objects   Reads and saves leads and tickets.
	 * @param SynchronizationContractServiceInterface $contracts Reads and persists contracts.
	 * @param LoggerInterface                         $logger    Records an object that could not be moved.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	public function __construct(
		private readonly OrObjectService $objects,
		private readonly SynchronizationContractServiceInterface $contracts,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Move the Jira ids of every lead and ticket, or count what a move would do.
	 *
	 * @param boolean $apply False for a dry run.
	 * @param string  $site  The Jira site address, for the browse address of a contract that has none; empty keeps the key only.
	 *
	 * @return array<string, int> `scanned`, `jiraObjects`, `noContract`, `contractsUpdated`, `objectsCleared`, `failed`.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	public function run(bool $apply, string $site=''): array {
		$this->apply  = $apply;
		$this->site   = $site;
		$this->counts = ['scanned' => 0, 'jiraObjects' => 0, 'noContract' => 0, 'contractsUpdated' => 0, 'objectsCleared' => 0, 'failed' => 0];
		array_map($this->schema(...), self::SCHEMAS);

		return $this->counts;
	}//end run()

	/**
	 * The Jira key a lead or ticket still holds, or null when it holds none.
	 *
	 * @param array<string, mixed> $data The object data.
	 *
	 * @return string|null The key.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	public function keyOf(array $data): ?string {
		$key = trim((string)($data['externalKey'] ?? ''));
		if (strtolower((string)($data['externalSystem'] ?? '')) !== 'jira' || $key === '') {
			return null;
		}

		return $key;
	}//end keyOf()

	/**
	 * The fields a contract still lacks: the key, and the browse address when a site is given.
	 *
	 * @param array<string, mixed>  $contract The contract data.
	 * @param array<string, string> $ids      The `key` and the `site` address.
	 *
	 * @return array<string, string> The fields to set; empty when the contract holds them.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	public function contractUpdate(array $contract, array $ids): array {
		$update = [];
		if (trim((string)($contract['originKey'] ?? '')) === '') {
			$update['originKey'] = $ids['key'];
		}

		$site = rtrim(trim($ids['site']), '/');
		if (trim((string)($contract['originUrl'] ?? '')) === '' && $site !== '') {
			$update['originUrl'] = $site . '/browse/' . $ids['key'];
		}

		return $update;
	}//end contractUpdate()

	/**
	 * The object data without the two Jira fields.
	 *
	 * @param array<string, mixed> $data The object data.
	 *
	 * @return array<string, mixed> The data, with every other field as it was.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	public function cleared(array $data): array {
		unset($data['externalSystem'], $data['externalKey']);

		return $data;
	}//end cleared()

	/**
	 * Every object of one schema, page by page.
	 *
	 * @param string $schema The schema.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	private function schema(string $schema): void {
		$this->current = $schema;
		$offset        = 0;
		do {
			$page = $this->page(schema: $schema, offset: $offset);
			array_map(fn (ObjectEntity $object) => $this->one(object: $object), $page);
			$offset += self::PAGE;
		} while (count($page) === self::PAGE);
	}//end schema()

	/**
	 * One lead or ticket: counted, and moved when it still holds a Jira key and has a contract.
	 *
	 * @param ObjectEntity $object The object.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	private function one(ObjectEntity $object): void {
		$this->counts['scanned']++;
		$key = $this->keyOf(data: ($object->getObject() ?? []));
		if ($key === null) {
			return;
		}

		$this->counts['jiraObjects']++;
		$contracts = $this->crmContracts(uuid: (string)$object->getUuid());
		if ($contracts === []) {
			$this->counts['noContract']++;
			return;
		}

		$this->attempt(object: $object, contracts: $this->withKey(contracts: $contracts, key: $key));
	}//end one()

	/**
	 * Pair each contract with the ids it should hold.
	 *
	 * @param list<array<string, mixed>> $contracts The contracts.
	 * @param string                     $key       The Jira key.
	 *
	 * @return list<array{contract: array<string, mixed>, ids: array<string, string>}> The pairs.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	private function withKey(array $contracts, string $key): array {
		$ids = ['key' => $key, 'site' => $this->site];

		return array_map(static fn (array $contract): array => ['contract' => $contract, 'ids' => $ids], $contracts);
	}//end withKey()

	/**
	 * Move one object's key; a failure is counted and logged, and the object keeps its fields.
	 *
	 * @param ObjectEntity                                                                     $object    The object.
	 * @param list<array{contract: array<string, mixed>, ids: array<string, string>}> $contracts Its contracts with their ids.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	private function attempt(ObjectEntity $object, array $contracts): void {
		try {
			array_map($this->fill(...), $contracts);
			if ($this->apply === true) {
				$this->save(object: $object);
			}

			$this->counts['objectsCleared']++;
		} catch (Throwable $exception) {
			$this->counts['failed']++;
			$this->logger->error(
				'[CrmJiraIdsMigration] An object kept its Jira ids: ' . $exception->getMessage(),
				['object' => $object->getUuid(), 'exception' => $exception]
			);
		}
	}//end attempt()

	/**
	 * Give one contract the key and address it lacks.
	 *
	 * @param array{contract: array<string, mixed>, ids: array<string, string>} $pair The contract with its ids.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	private function fill(array $pair): void {
		$update = $this->contractUpdate(contract: $pair['contract'], ids: $pair['ids']);
		if ($update !== [] && $this->apply === true) {
			$this->contracts->persist(contract: array_merge($pair['contract'], $update));
		}

		$this->counts['contractsUpdated'] += (int)($update !== []);
	}//end fill()

	/**
	 * The `crm-issues` contracts whose target is the object.
	 *
	 * @param string $uuid The object uuid.
	 *
	 * @return list<array<string, mixed>> Each contract's data with its `uuid`.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	private function crmContracts(string $uuid): array {
		$found = [];
		foreach ($this->contracts->findAllObjects(filters: ['targetId' => $uuid]) as $contract) {
			$data = ($contract->getObject() ?? []);
			if ((string)($data['synchronizationId'] ?? '') === self::SYNCHRONIZATION) {
				$found[] = array_merge($data, ['uuid' => (string)$contract->getUuid()]);
			}
		}

		return $found;
	}//end crmContracts()

	/**
	 * One page of leads or tickets, oldest first.
	 *
	 * @param string  $schema The schema.
	 * @param integer $offset The first row.
	 *
	 * @return list<ObjectEntity> The objects.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	private function page(string $schema, int $offset): array {
		$result = $this->objects->findAll(
			config: ['filters' => ['register' => 'pipelinq', 'schema' => $schema], 'limit' => self::PAGE, 'offset' => $offset, 'sort' => ['created' => 'ASC']],
			_rbac: false,
			_multitenancy: false
		);

		return array_values(array_filter(($result['results'] ?? $result), static fn ($item): bool => $item instanceof ObjectEntity));
	}//end page()

	/**
	 * Save an object silently, without its Jira fields: no event, so no flow starts on it.
	 *
	 * @param ObjectEntity $object The object.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	private function save(ObjectEntity $object): void {
		$this->objects->saveObject(
			object: $this->cleared(data: ($object->getObject() ?? [])),
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: 'pipelinq', schema: $this->current),
				uuid: (string)$object->getUuid(),
				policy: new SavePolicy(silent: true)
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end save()
}//end class
