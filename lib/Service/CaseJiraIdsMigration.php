<?php

/**
 * Integriq CaseJiraIdsMigration: moves the Jira ids of existing dossiq cases onto their contracts.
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
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

use OCA\Integriq\Command\ContractIds\ExternalReferenceMigration;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SavePolicy;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Override;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Pages through every dossiq case. A Jira case whose `jira-issues` contract is found hands its key
 * and browse address to that contract (where the contract does not hold them yet), and is then
 * saved without `originSystem`, `originIdentifier` and the `externeSleutel` and `issueUrl`
 * properties, silently, so no flow runs. A Jira case without such a contract is left as it is
 * and counted, because the outbound flows still read its fields. A dry run only counts.
 *
 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
 */
class CaseJiraIdsMigration implements ExternalReferenceMigration {

	/**
	 * The synchronization of Jira issues to cases.
	 */
	public const SYNCHRONIZATION = 'jira-issues';

	/**
	 * Cases read per page.
	 */
	private const PAGE = 200;

	/**
	 * The ids a `jira-issues` contract may carry as its synchronizationId: the slug and the uuid.
	 *
	 * @var list<string>|null
	 */
	private ?array $syncIds = null;

	/**
	 * Whether this run saves (false: a dry run).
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
	 * @param OrObjectService                         $objects   Reads and saves cases.
	 * @param SynchronizationContractServiceInterface $contracts Reads and updates contracts.
	 * @param LoggerInterface                         $logger    Records a case that could not be moved.
	 * @param CaseJiraIds                             $jiraIds   Reads and clears a case's Jira ids.
	 */
	public function __construct(
		private readonly OrObjectService $objects,
		private readonly SynchronizationContractServiceInterface $contracts,
		private readonly LoggerInterface $logger,
		private readonly CaseJiraIds $jiraIds,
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
		return 'dossiq case (Jira)';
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
		return ($counts['casesCleared'] ?? 0);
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
		return ($counts['noContract'] ?? 0);
	}//end withoutContract()


	/**
	 * Move the Jira ids of every case, or count what a move would do.
	 *
	 * @param boolean $apply False for a dry run.
	 *
	 * @return array<string, int> `scanned`, `jiraCases`, `noContract`, `contractsUpdated`, `casesCleared`, `failed`.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	#[Override]
	public function run(bool $apply): array {
		$this->apply = $apply;
		$this->counts = ['scanned' => 0, 'jiraCases' => 0, 'noContract' => 0, 'contractsUpdated' => 0, 'casesCleared' => 0, 'failed' => 0];
		$offset = 0;
		do {
			$page = $this->page(offset: $offset);
			foreach ($page as $case) {
				$this->counts['scanned']++;
				$this->one(case: $case);
			}

			$offset += self::PAGE;
			$full = (count($page) === self::PAGE);
		} while ($full === true);

		return $this->counts;
	}//end run()

	/**
	 * One case.
	 *
	 * @param ObjectEntity $case The case.
	 *
	 * @return void
	 */
	private function one(ObjectEntity $case): void {
		if ($this->jiraIds->idsOf(case: ($case->getObject() ?? [])) === null) {
			return;
		}

		$this->counts['jiraCases']++;
		$contracts = $this->jiraContracts(caseUuid: (string)$case->getUuid());
		if ($contracts === []) {
			$this->counts['noContract']++;
			return;
		}

		$this->attempt(case: $case, contracts: $contracts);
	}//end one()

	/**
	 * Move one case's ids; a failure is counted and logged, and the case keeps its ids.
	 *
	 * @param ObjectEntity               $case      The case.
	 * @param list<array<string, mixed>> $contracts Its `jira-issues` contracts.
	 *
	 * @return void
	 */
	private function attempt(ObjectEntity $case, array $contracts): void {
		try {
			$this->move(case: $case, contracts: $contracts);
		} catch (Throwable $exception) {
			$this->counts['failed']++;
			$this->logger->error(
				'[CaseJiraIdsMigration] A case kept its Jira ids: ' . $exception->getMessage(),
				['case' => $case->getUuid(), 'exception' => $exception]
			);
		}
	}//end attempt()

	/**
	 * Hand the ids to the contracts, then clear them from the case; a dry run only counts.
	 *
	 * @param ObjectEntity               $case      The case.
	 * @param list<array<string, mixed>> $contracts Its `jira-issues` contracts.
	 *
	 * @return void
	 */
	private function move(ObjectEntity $case, array $contracts): void {
		$data = ($case->getObject() ?? []);
		$ids = ($this->jiraIds->idsOf(case: $data) ?? ['key' => '', 'url' => '']);
		foreach ($contracts as $contract) {
			$update = $this->jiraIds->contractUpdate(contract: $contract, ids: $ids);
			if ($update !== [] && $this->apply === true) {
				$this->contracts->updateFromArray(id: (string)$contract['uuid'], object: $update);
			}

			$this->counts['contractsUpdated'] += (int)($update !== []);
		}

		if ($this->apply === true) {
			$this->save(uuid: (string)$case->getUuid(), data: $this->jiraIds->cleared(case: $data));
		}

		$this->counts['casesCleared']++;
	}//end move()

	/**
	 * The `jira-issues` contracts whose target is the case.
	 *
	 * @param string $caseUuid The case uuid.
	 *
	 * @return list<array<string, mixed>> Each contract's data with its `uuid`.
	 */
	private function jiraContracts(string $caseUuid): array {
		$found = [];
		foreach ($this->contracts->findAllObjects(filters: ['targetId' => $caseUuid]) as $contract) {
			$data = ($contract->getObject() ?? []);
			if (in_array((string)($data['synchronizationId'] ?? ''), $this->syncIds(), true) === true) {
				$found[] = array_merge($data, ['uuid' => (string)$contract->getUuid()]);
			}
		}

		return $found;
	}//end jiraContracts()

	/**
	 * The slug and, when the synchronization exists, the uuid of `jira-issues`.
	 *
	 * @return list<string> The ids.
	 */
	private function syncIds(): array {
		if ($this->syncIds === null) {
			$this->syncIds = [self::SYNCHRONIZATION];
			try {
				$options = new ObjectFindOptions(register: 'integriq', schema: 'synchronization');
				$sync = $this->objects->find(id: self::SYNCHRONIZATION, options: $options, _rbac: false);
				$this->syncIds[] = (string)$sync?->getUuid();
			} catch (Throwable) {
				// Without the synchronization object, contracts carry its slug only.
				$this->syncIds = [self::SYNCHRONIZATION];
			}
		}

		return $this->syncIds;
	}//end syncIds()

	/**
	 * One page of cases, oldest first.
	 *
	 * @param integer $offset The first row.
	 *
	 * @return list<ObjectEntity> The cases.
	 */
	private function page(int $offset): array {
		$result = $this->objects->findAll(
			config: ['filters' => ['register' => 'dossiq', 'schema' => 'case'], 'limit' => self::PAGE, 'offset' => $offset, 'sort' => ['created' => 'ASC']],
			_rbac: false,
			_multitenancy: false
		);

		return array_values(array_filter(($result['results'] ?? $result), static fn ($item): bool => $item instanceof ObjectEntity));
	}//end page()

	/**
	 * Save a case silently: no event, so no flow starts on it.
	 *
	 * @param string               $uuid The case uuid.
	 * @param array<string, mixed> $data The case data without its Jira ids.
	 *
	 * @return void
	 */
	private function save(string $uuid, array $data): void {
		$this->objects->saveObject(
			object: $data,
			options: new ObjectSaveOptions(
				target: new ObjectFindTarget(register: 'dossiq', schema: 'case'),
				uuid: $uuid,
				policy: new SavePolicy(silent: true)
			),
			_rbac: false,
			_multitenancy: false
		);
	}//end save()
}//end class
