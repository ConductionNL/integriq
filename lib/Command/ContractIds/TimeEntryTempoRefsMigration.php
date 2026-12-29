<?php

/**
 * Moves the Tempo worklog id off existing humaniq time entries onto their tempo-worklogs contracts.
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

use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SavePolicy;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Override;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Pages through every humaniq time entry. An entry that still carries `sourceRef` (the Tempo
 * worklog id the package wrote before 27 Dec 2026) gets it on a `tempo-worklogs` contract: an
 * existing contract that targets the entry gains it as `originKey` where it holds none, and an
 * entry without one (created in cloud and written to Tempo before the change) gets a new contract,
 * origin the worklog, target the entry. The entry is then saved silently without `sourceRef`,
 * nothing else changed. Without apply it only counts.
 *
 * @category Command
 * @package  OCA\Integriq\Command\ContractIds
 * @author   Conduction Development Team <info@conduction.nl>
 * @license  EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 * @link     https://github.com/ConductionNL/integriq
 *
 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
 */
class TimeEntryTempoRefsMigration implements ExternalReferenceMigration {

	/**
	 * The synchronization whose contracts hold the worklog ids.
	 */
	public const SYNCHRONIZATION = 'tempo-worklogs';

	/**
	 * The time entry field the package wrote the worklog id to.
	 */
	public const FIELD = 'sourceRef';

	/**
	 * Entries per page.
	 */
	private const PAGE = 200;

	/**
	 * The ids a tempo-worklogs contract may carry as its synchronization: the slug and, once read, the uuid.
	 *
	 * @var string[]|null
	 */
	private ?array $syncIds = null;

	/**
	 * Whether this run writes.
	 *
	 * @var boolean
	 */
	private bool $apply = false;

	/**
	 * The counts of this run.
	 *
	 * @var array<string, int>
	 */
	private array $counts = [];

	/**
	 * Constructor.
	 *
	 * @param OrObjectService                         $objects   OpenRegister's objects
	 * @param SynchronizationContractServiceInterface $contracts The contract store
	 * @param LoggerInterface                         $logger    The logger
	 */
	public function __construct(
		private readonly OrObjectService $objects,
		private readonly SynchronizationContractServiceInterface $contracts,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * The schema and source this migration cleans, for the report.
	 *
	 * @return string
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	#[Override]
	public function label(): string {
		return 'humaniq timeEntry (Tempo)';
	}//end label()

	/**
	 * How many objects the run changes (or would change), from its counts.
	 *
	 * @param array<string, int> $counts The counts run() returned.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	#[Override]
	public function changed(array $counts): int {
		return ($counts['entriesCleared'] ?? 0);
	}//end changed()

	/**
	 * How many of the objects with a reference had no contract, from its counts.
	 *
	 * @param array<string, int> $counts The counts run() returned.
	 *
	 * @return int
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	#[Override]
	public function withoutContract(array $counts): int {
		return ($counts['contractsCreated'] ?? 0);
	}//end withoutContract()

	/**
	 * Move the worklog ids, or only count them.
	 *
	 * @param bool $apply Whether to write.
	 *
	 * @return array<string, int> scanned, tempoEntries, contractsCreated, contractsUpdated, entriesCleared, failed.
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	#[Override]
	public function run(bool $apply): array {
		$this->apply  = $apply;
		$this->counts = ['scanned' => 0, 'tempoEntries' => 0, 'contractsCreated' => 0, 'contractsUpdated' => 0, 'entriesCleared' => 0, 'failed' => 0];
		$offset       = 0;
		do {
			$page = $this->page(offset: $offset);
			foreach ($page as $entry) {
				$this->counts['scanned']++;
				$this->one(entry: $entry);
			}

			$offset += self::PAGE;
			$full    = (count($page) === self::PAGE);
		} while ($full === true);

		return $this->counts;
	}//end run()

	/**
	 * The contract a worklog id gets when its entry has none.
	 *
	 * @param string $entryUuid The time entry.
	 * @param string $worklogId The Tempo worklog id.
	 *
	 * @return array<string, string> The contract.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) The flow's contract step derives the uuid through the same static.
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	public function newContract(string $entryUuid, string $worklogId): array {
		return [
			'uuid'              => SynchronizationContractService::deriveContractUuid(synchronizationId: self::SYNCHRONIZATION, originId: $worklogId),
			'synchronizationId' => self::SYNCHRONIZATION,
			'originId'          => $worklogId,
			'targetId'          => $entryUuid,
			'originKey'         => $worklogId,
		];
	}//end newContract()

	/**
	 * The entry without its worklog id, everything else as it was.
	 *
	 * @param array<string, mixed> $entry The entry data.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	public static function cleared(array $entry): array {
		unset($entry[self::FIELD]);
		return $entry;
	}//end cleared()

	/**
	 * Handle one entry.
	 *
	 * @param ObjectEntity $entry The time entry.
	 *
	 * @return void
	 */
	private function one(ObjectEntity $entry): void {
		$data      = ($entry->getObject() ?? []);
		$worklogId = trim((string)($data[self::FIELD] ?? ''));
		if ($worklogId === '') {
			return;
		}

		$this->counts['tempoEntries']++;
		$uuid = (string)$entry->getUuid();
		try {
			$this->link(entryUuid: $uuid, worklogId: $worklogId);
			if ($this->apply === true) {
				$this->save(uuid: $uuid, data: self::cleared(entry: $data));
			}

			$this->counts['entriesCleared']++;
		} catch (Throwable $exception) {
			$this->counts['failed']++;
			$this->logger->error(
				'[TimeEntryTempoRefsMigration] A time entry kept its Tempo worklog id: ' . $exception->getMessage(),
				['entry' => $uuid, 'exception' => $exception]
			);
		}
	}//end one()

	/**
	 * Put the worklog id on the entry's contract, creating the contract when there is none.
	 *
	 * @param string $entryUuid The time entry.
	 * @param string $worklogId The Tempo worklog id.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the worklog already has a contract for another entry.
	 */
	private function link(string $entryUuid, string $worklogId): void {
		$contracts = $this->tempoContracts(entryUuid: $entryUuid);
		if ($contracts === []) {
			if ($this->apply === true && $this->contracts->claim(contract: $this->newContract(entryUuid: $entryUuid, worklogId: $worklogId)) === null) {
				throw new RuntimeException('Worklog ' . $worklogId . ' already has a tempo-worklogs contract for another entry.');
			}

			$this->counts['contractsCreated']++;
			return;
		}

		foreach ($contracts as $contract) {
			if (trim((string)($contract['originKey'] ?? '')) !== '') {
				continue;
			}

			if ($this->apply === true) {
				$this->contracts->updateFromArray(id: (string)$contract['uuid'], object: ['originKey' => $worklogId]);
			}

			$this->counts['contractsUpdated']++;
		}
	}//end link()

	/**
	 * The tempo-worklogs contracts that target an entry, each with its `uuid`.
	 *
	 * @param string $entryUuid The time entry.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function tempoContracts(string $entryUuid): array {
		$found = [];
		foreach ($this->contracts->findAllObjects(filters: ['targetId' => $entryUuid]) as $contract) {
			$data = ($contract->getObject() ?? []);
			if (in_array((string)($data['synchronizationId'] ?? ''), $this->syncIds(), true) === true) {
				$found[] = array_merge($data, ['uuid' => (string)$contract->getUuid()]);
			}
		}

		return $found;
	}//end tempoContracts()

	/**
	 * The slug of the synchronization and, when it exists, its uuid.
	 *
	 * @return string[]
	 */
	private function syncIds(): array {
		if ($this->syncIds === null) {
			$this->syncIds = [self::SYNCHRONIZATION];
			try {
				$options = new ObjectFindOptions(register: 'integriq', schema: 'synchronization');
				$sync    = $this->objects->find(id: self::SYNCHRONIZATION, options: $options, _rbac: false);
				if ($sync !== null) {
					$this->syncIds[] = (string)$sync->getUuid();
				}
			} catch (Throwable) {
				// Without the synchronization object, contracts carry its slug only.
				$this->syncIds = [self::SYNCHRONIZATION];
			}
		}

		return $this->syncIds;
	}//end syncIds()

	/**
	 * One page of time entries, oldest first.
	 *
	 * @param int $offset Where the page starts.
	 *
	 * @return list<ObjectEntity>
	 */
	private function page(int $offset): array {
		$result = $this->objects->findAll(
			config: [
				'filters' => ['register' => 'humaniq', 'schema' => 'timeEntry'],
				'limit'   => self::PAGE,
				'offset'  => $offset,
				'sort'    => ['created' => 'ASC'],
			],
			_rbac: false,
			_multitenancy: false
		);

		return array_values(array_filter(($result['results'] ?? $result), static fn ($item): bool => $item instanceof ObjectEntity));
	}//end page()

	/**
	 * Save an entry silently.
	 *
	 * @param string               $uuid The entry.
	 * @param array<string, mixed> $data The data to keep.
	 *
	 * @return void
	 */
	private function save(string $uuid, array $data): void {
		$this->objects->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: 'humaniq', schema: 'timeEntry'),
				uuid: $uuid,
				policy: new SavePolicy(silent: true)
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end save()
}//end class
