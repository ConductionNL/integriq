<?php

/**
 * Integriq CrmJiraIdsMigration: moves the Jira ids of existing pipelinq leads and tickets onto their contracts.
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
 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
 */

declare(strict_types=1);

namespace OCA\Integriq\Command\ContractIds;

use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Pages through every pipelinq lead and ticket. One that still holds a Jira key (`externalSystem`
 * `jira`) hands the key, and the browse address when a site is given, to its `crm-issues` contract
 * (where the contract does not hold them yet) and is then saved without `externalSystem` and
 * `externalKey`, silently, so no flow runs. An object written before the flow kept contracts has
 * none: Jira gives the issue id for its key and the contract is claimed under the uuid the flow's
 * contract step derives, so the next poll updates that contract. An object whose issue Jira does
 * not give keeps its fields and is counted. A dry run reads Jira but writes nothing.
 *
 * @psalm-type ContractPair = array{contract: array<string, mixed>, ids: array<string, string>}
 * @psalm-type MovePlan = array{contracts: list<ContractPair>, created: array<string, mixed>|null}
 *
 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
 */
class CrmJiraIdsMigration extends ObjectIdsMigration {

	/**
	 * The synchronization of Jira CRM issues to leads and tickets.
	 */
	public const SYNCHRONIZATION = 'crm-issues';

	/**
	 * The pipelinq schemas that held the Jira fields.
	 */
	public const SCHEMAS = ['lead', 'ticket'];

	/**
	 * The count raised for every object saved without its key.
	 */
	protected const CLEARED = 'objectsCleared';

	/**
	 * The log message of an object that kept its ids.
	 */
	protected const KEPT = '[CrmJiraIdsMigration] An object kept its Jira ids: ';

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
	 * Constructor.
	 *
	 * @param OrObjectService                         $objects   Reads and saves leads and tickets.
	 * @param SynchronizationContractServiceInterface $contracts Reads and persists contracts.
	 * @param LoggerInterface                         $logger    Records an object that could not be moved.
	 * @param JiraIssueLookup                         $issues    Gives the issue id of a key that has no contract yet.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	public function __construct(
		OrObjectService $objects,
		SynchronizationContractServiceInterface $contracts,
		LoggerInterface $logger,
		private readonly JiraIssueLookup $issues,
	) {
		parent::__construct(objects: $objects, contracts: $contracts, logger: $logger);
	}//end __construct()

	/**
	 * Move the Jira ids of every lead and ticket, or count what a move would do.
	 *
	 * @param boolean $apply False for a dry run.
	 * @param string  $site  The Jira site address, for the browse address of a contract that has none; empty keeps the key only.
	 *
	 * @return array<string, int> `scanned`, `jiraObjects`, `noContract`, `contractsCreated`, `contractsUpdated`, `objectsCleared`, `failed`.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	public function run(bool $apply, string $site=''): array {
		$this->apply  = $apply;
		$this->site   = $site;
		$this->counts = [
			'scanned' => 0,
			'jiraObjects' => 0,
			'noContract' => 0,
			'contractsCreated' => 0,
			'contractsUpdated' => 0,
			'objectsCleared' => 0,
			'failed' => 0,
		];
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
	 * The contract of an object that has none: the one the flow's contract step would claim for the issue.
	 *
	 * @param string                                       $uuid  The object uuid.
	 * @param array{id: string, site: string, key: string} $issue The issue id and site from Jira, with the Jira key.
	 *
	 * @return array<string, mixed> The contract, under its derived uuid.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) The flow's contract step derives the uuid through the same static.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	public function newContract(string $uuid, array $issue): array {
		$contract = [
			'uuid' => SynchronizationContractService::deriveContractUuid(synchronizationId: self::SYNCHRONIZATION, originId: $issue['id']),
			'synchronizationId' => self::SYNCHRONIZATION,
			'originId' => $issue['id'],
			'targetId' => $uuid,
			'originKey' => $issue['key'],
		];
		$site = $this->siteOr(fallback: $issue['site']);
		if ($site !== '') {
			$contract['originUrl'] = $site . '/browse/' . $issue['key'];
		}

		return $contract;
	}//end newContract()

	/**
	 * The pipelinq schema being read.
	 *
	 * @return array{register: string, schema: string}
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	protected function where(): array {
		return ['register' => 'pipelinq', 'schema' => $this->current];
	}//end where()

	/**
	 * One lead or ticket: moved when it still holds a Jira key and has, or can get, a contract.
	 *
	 * @param ObjectEntity $object The object.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	protected function one(ObjectEntity $object): void {
		$key = $this->keyOf(data: ($object->getObject() ?? []));
		if ($key === null) {
			return;
		}

		$this->counts['jiraObjects']++;
		$plan = $this->plan(uuid: (string)$object->getUuid(), key: $key);
		if ($plan === null) {
			$this->counts['noContract']++;
			return;
		}

		$this->attempt(object: $object, plan: $plan);
	}//end one()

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
		$this->walk();
	}//end schema()

	/**
	 * What moving one object's key takes: its contracts paired with their ids, or the contract to claim.
	 *
	 * @param string $uuid The object uuid.
	 * @param string $key  The Jira key.
	 *
	 * @return MovePlan|null The contracts paired with their ids and the contract to claim; null when the object
	 *     has no contract and Jira does not give its issue.
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	private function plan(string $uuid, string $key): ?array {
		$contracts = $this->contractsMatching(filters: ['targetId' => $uuid], syncIds: [self::SYNCHRONIZATION]);
		if ($contracts !== []) {
			return ['contracts' => $this->withKey(contracts: $contracts, key: $key), 'created' => null];
		}

		$issue = $this->issues->find(key: $key);
		if ($issue === null) {
			return null;
		}

		return ['contracts' => [], 'created' => $this->newContract(uuid: $uuid, issue: array_merge($issue, ['key' => $key]))];
	}//end plan()

	/**
	 * Pair each contract with the ids it should hold.
	 *
	 * @param list<array<string, mixed>> $contracts The contracts.
	 * @param string                     $key       The Jira key.
	 *
	 * @return list<ContractPair> The pairs.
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
	 * @param ObjectEntity $object The object.
	 * @param MovePlan     $plan   Its contracts with their ids, and the contract to claim for an object that has none.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
	 */
	private function attempt(ObjectEntity $object, array $plan): void {
		try {
			if ($plan['created'] !== null) {
				$this->claimNew(contract: $plan['created'], owner: 'object');
			}

			array_map($this->fill(...), $plan['contracts']);
			$this->clear(uuid: (string)$object->getUuid(), data: $this->cleared(data: ($object->getObject() ?? [])));
		} catch (Throwable $exception) {
			$this->failed(exception: $exception, object: ['object' => $object->getUuid()]);
		}
	}//end attempt()

	/**
	 * The run's site address without a trailing slash, else the one given.
	 *
	 * @param string $fallback The site address to use when the run has none.
	 *
	 * @return string The address.
	 */
	private function siteOr(string $fallback): string {
		$site = rtrim(trim($this->site), '/');
		if ($site === '') {
			return $fallback;
		}

		return $site;
	}//end siteOr()

	/**
	 * Give one contract the key and address it lacks.
	 *
	 * @param ContractPair $pair The contract with its ids.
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
}//end class
