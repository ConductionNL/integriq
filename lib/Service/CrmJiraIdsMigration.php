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
	 * Constructor.
	 *
	 * @param OrObjectService                         $objects   Reads and saves leads and tickets.
	 * @param SynchronizationContractServiceInterface $contracts Reads and persists contracts.
	 * @param LoggerInterface                         $logger    Records an object that could not be moved.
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
		$counts = ['scanned' => 0, 'jiraObjects' => 0, 'noContract' => 0, 'contractsUpdated' => 0, 'objectsCleared' => 0, 'failed' => 0];
		foreach (self::SCHEMAS as $schema) {
			$offset = 0;
			do {
				$page = $this->page(schema: $schema, offset: $offset);
				foreach ($page as $object) {
					$counts['scanned']++;
					$this->one(object: $object, schema: $schema, apply: $apply, site: $site, counts: $counts);
				}

				$offset += self::PAGE;
				$full = (count($page) === self::PAGE);
			} while ($full === true);
		}

		return $counts;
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
	 * @param array<string, mixed> $contract The contract data.
	 * @param string               $key      The Jira key.
	 * @param string               $site     The Jira site address.
	 *
	 * @return array<string, string> The fields to set; empty when the contract holds them.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	public function contractUpdate(array $contract, string $key, string $site): array {
		$update = [];
		if (trim((string)($contract['originKey'] ?? '')) === '') {
			$update['originKey'] = $key;
		}

		$site = rtrim(trim($site), '/');
		if (trim((string)($contract['originUrl'] ?? '')) === '' && $site !== '') {
			$update['originUrl'] = $site . '/browse/' . $key;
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
	 * One lead or ticket.
	 *
	 * @param ObjectEntity     $object The object.
	 * @param string           $schema Its schema.
	 * @param boolean          $apply  False for a dry run.
	 * @param string           $site   The Jira site address.
	 * @param array<string,int> $counts The counts, updated in place.
	 *
	 * @return void
	 */
	private function one(ObjectEntity $object, string $schema, bool $apply, string $site, array &$counts): void {
		$data = ($object->getObject() ?? []);
		$key  = $this->keyOf(data: $data);
		if ($key === null) {
			return;
		}

		$counts['jiraObjects']++;
		$contracts = $this->crmContracts(uuid: (string)$object->getUuid());
		if ($contracts === []) {
			$counts['noContract']++;
			return;
		}

		try {
			foreach ($contracts as $contract) {
				$update = $this->contractUpdate(contract: $contract, key: $key, site: $site);
				if ($update !== [] && $apply === true) {
					$this->contracts->persist(contract: array_merge($contract, $update));
				}

				$counts['contractsUpdated'] += (int)($update !== []);
			}

			if ($apply === true) {
				$this->save(schema: $schema, uuid: (string)$object->getUuid(), data: $this->cleared(data: $data));
			}

			$counts['objectsCleared']++;
		} catch (Throwable $exception) {
			$counts['failed']++;
			$this->logger->error(
				'[CrmJiraIdsMigration] An object kept its Jira ids: ' . $exception->getMessage(),
				['object' => $object->getUuid(), 'exception' => $exception]
			);
		}
	}//end one()

	/**
	 * The `crm-issues` contracts whose target is the object.
	 *
	 * @param string $uuid The object uuid.
	 *
	 * @return list<array<string, mixed>> Each contract's data with its `uuid`.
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
	 * Save an object silently: no event, so no flow starts on it.
	 *
	 * @param string               $schema The schema.
	 * @param string               $uuid   The object uuid.
	 * @param array<string, mixed> $data   The data without its Jira fields.
	 *
	 * @return void
	 */
	private function save(string $schema, string $uuid, array $data): void {
		$this->objects->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: 'pipelinq', schema: $schema),
				uuid: $uuid,
				policy: new SavePolicy(silent: true)
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end save()
}//end class
