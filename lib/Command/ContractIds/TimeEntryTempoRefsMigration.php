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
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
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
class TimeEntryTempoRefsMigration {

	/**
	 * The synchronization whose contracts hold the worklog ids.
	 */
	public const SYNCHRONIZATION = 'tempo-worklogs';

	/**
	 * The time entry field the package wrote the worklog id to.
	 */
	public const FIELD = 'sourceRef';

	/**
	 * Whether this run writes.
	 *
	 * @var boolean
	 */
	private bool $apply = false;

	/**
	 * The counts of this run: scanned, tempoEntries, contractsCreated, contractsUpdated, entriesCleared, failed.
	 *
	 * @var array<string, int>
	 */
	private array $counts = [];

	/**
	 * Constructor.
	 *
	 * @param ContractMigrationStore                  $store     Pages, silent saves and contract lookups
	 * @param SynchronizationContractServiceInterface $contracts The contract store, for claims and updates
	 * @param LoggerInterface                         $logger    The logger
	 */
	public function __construct(
		private readonly ContractMigrationStore $store,
		private readonly SynchronizationContractServiceInterface $contracts,
		private readonly LoggerInterface $logger,
	) {
	}//end __construct()

	/**
	 * Move the worklog ids, or only count them.
	 *
	 * @param bool $apply Whether to write.
	 *
	 * @return array<string, int> scanned, tempoEntries, contractsCreated, contractsUpdated, entriesCleared, failed.
	 *
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 */
	public function run(bool $apply): array {
		$this->apply  = $apply;
		$this->counts = ['scanned' => 0, 'tempoEntries' => 0, 'contractsCreated' => 0, 'contractsUpdated' => 0, 'entriesCleared' => 0, 'failed' => 0];
		foreach ($this->store->each(target: self::target()) as $entry) {
			$this->counts['scanned']++;
			$this->one(entry: $entry);
		}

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
	 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) The flow's contract step derives the uuid through the same static.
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
	 * The register and schema of time entries.
	 *
	 * @return ObjectFindTarget
	 */
	private static function target(): ObjectFindTarget {
		return new ObjectFindTarget(register: 'humaniq', schema: 'timeEntry');
	}//end target()

	/**
	 * Handle one entry: move its worklog id when it has one.
	 *
	 * @param ObjectEntity $entry The time entry.
	 *
	 * @return void
	 */
	private function one(ObjectEntity $entry): void {
		$worklogId = trim((string)(($entry->getObject() ?? [])[self::FIELD] ?? ''));
		if ($worklogId === '') {
			return;
		}

		$this->counts['tempoEntries']++;
		try {
			$this->move(entry: $entry, worklogId: $worklogId);
		} catch (Throwable $exception) {
			$this->failed(entry: $entry, exception: $exception);
		}
	}//end one()

	/**
	 * Count and log an entry that kept its worklog id.
	 *
	 * @param ObjectEntity $entry     The time entry.
	 * @param Throwable    $exception Why.
	 *
	 * @return void
	 */
	private function failed(ObjectEntity $entry, Throwable $exception): void {
		$this->counts['failed']++;
		$this->logger->error(
			'[TimeEntryTempoRefsMigration] A time entry kept its Tempo worklog id: ' . $exception->getMessage(),
			['entry' => $entry->getUuid(), 'exception' => $exception]
		);
	}//end failed()

	/**
	 * Put the worklog id on the entry's contract and clear the entry.
	 *
	 * @param ObjectEntity $entry     The time entry.
	 * @param string       $worklogId The Tempo worklog id.
	 *
	 * @return void
	 */
	private function move(ObjectEntity $entry, string $worklogId): void {
		$uuid      = (string)$entry->getUuid();
		$contracts = $this->store->contractsTargeting(synchronization: self::SYNCHRONIZATION, targetUuid: $uuid);
		if ($contracts === []) {
			$this->create(entryUuid: $uuid, worklogId: $worklogId);
		}

		foreach ($contracts as $contract) {
			$this->fillKey(contract: $contract, worklogId: $worklogId);
		}

		if ($this->apply === true) {
			$this->clear(entry: $entry);
		}

		$this->counts['entriesCleared']++;
	}//end move()

	/**
	 * Save the entry silently without its worklog id.
	 *
	 * @param ObjectEntity $entry The time entry.
	 *
	 * @return void
	 */
	private function clear(ObjectEntity $entry): void {
		$this->store->save(
			options: $this->store->silentSave(target: self::target(), uuid: (string)$entry->getUuid()),
			data: self::cleared(entry: ($entry->getObject() ?? []))
		);
	}//end clear()

	/**
	 * Create the contract of an entry that has none.
	 *
	 * A dry run only reads whether the derived contract uuid is taken, so it counts
	 * the same failures an apply would meet.
	 *
	 * @param string $entryUuid The time entry.
	 * @param string $worklogId The Tempo worklog id.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the worklog already has a contract for another entry.
	 */
	private function create(string $entryUuid, string $worklogId): void {
		$contract = $this->newContract(entryUuid: $entryUuid, worklogId: $worklogId);
		$taken    = match ($this->apply) {
			true => $this->contracts->claim(contract: $contract) === null,
			false => $this->contracts->findObject(id: $contract['uuid']) !== null,
		};

		if ($taken === true) {
			throw new RuntimeException('Worklog ' . $worklogId . ' already has a tempo-worklogs contract for another entry.');
		}

		$this->counts['contractsCreated']++;
	}//end create()

	/**
	 * Give a contract the worklog id as its key when it holds none.
	 *
	 * @param array<string, mixed> $contract  The contract, with its `uuid`.
	 * @param string               $worklogId The Tempo worklog id.
	 *
	 * @return void
	 */
	private function fillKey(array $contract, string $worklogId): void {
		if (trim((string)($contract['originKey'] ?? '')) !== '') {
			return;
		}

		if ($this->apply === true) {
			$this->contracts->updateFromArray(id: (string)$contract['uuid'], object: ['originKey' => $worklogId]);
		}

		$this->counts['contractsUpdated']++;
	}//end fillKey()
}//end class
