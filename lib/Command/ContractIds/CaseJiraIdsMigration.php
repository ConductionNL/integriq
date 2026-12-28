<?php

/**
 * Integriq CaseJiraIdsMigration: moves the Jira ids of existing dossiq cases onto their contracts.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Command\ContractIds;

use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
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
class CaseJiraIdsMigration extends ObjectIdsMigration {

	/**
	 * The synchronization of Jira issues to cases.
	 */
	public const SYNCHRONIZATION = 'jira-issues';

	/**
	 * The log message of a case that kept its ids.
	 */
	protected const KEPT = '[CaseJiraIdsMigration] A case kept its Jira ids: ';

	/**
	 * The ids a `jira-issues` contract may carry as its synchronizationId: the slug and the uuid.
	 *
	 * @var list<string>|null
	 */
	private ?array $syncIds = null;

	/**
	 * Constructor.
	 *
	 * @param OrObjectService                         $objects   Reads and saves cases.
	 * @param SynchronizationContractServiceInterface $contracts Reads and updates contracts.
	 * @param LoggerInterface                         $logger    Records a case that could not be moved.
	 * @param CaseJiraIds                             $jiraIds   Reads and clears a case's Jira ids.
	 */
	public function __construct(
		OrObjectService $objects,
		SynchronizationContractServiceInterface $contracts,
		LoggerInterface $logger,
		private readonly CaseJiraIds $jiraIds,
	) {
		parent::__construct(objects: $objects, contracts: $contracts, logger: $logger);
	}//end __construct()

	/**
	 * Move the Jira ids of every case, or count what a move would do.
	 *
	 * @param boolean $apply False for a dry run.
	 *
	 * @return array<string, int> `scanned`, `jiraCases`, `noContract`, `contractsUpdated`, `casesCleared`, `failed`.
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	public function run(bool $apply): array {
		$this->apply = $apply;
		$this->counts = ['scanned' => 0, 'jiraCases' => 0, 'noContract' => 0, 'contractsUpdated' => 0, 'casesCleared' => 0, 'failed' => 0];
		$this->walk();

		return $this->counts;
	}//end run()

	/**
	 * Every dossiq case.
	 *
	 * @return array{register: string, schema: string}
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	protected function where(): array {
		return ['register' => 'dossiq', 'schema' => 'case'];
	}//end where()

	/**
	 * One case.
	 *
	 * @param ObjectEntity $object The case.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/jira-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-cases-hand-their-jira-ids-to-their-contracts
	 */
	protected function one(ObjectEntity $object): void {
		if ($this->jiraIds->idsOf(case: ($object->getObject() ?? [])) === null) {
			return;
		}

		$this->counts['jiraCases']++;
		$contracts = $this->contractsMatching(filters: ['targetId' => (string)$object->getUuid()], syncIds: $this->syncIds());
		if ($contracts === []) {
			$this->counts['noContract']++;
			return;
		}

		$this->attempt(case: $object, contracts: $contracts);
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
			$this->failed(exception: $exception, object: ['case' => $case->getUuid()]);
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
			$this->updateContract(contract: $contract, update: $this->jiraIds->contractUpdate(contract: $contract, ids: $ids));
		}

		$this->clear(uuid: (string)$case->getUuid(), data: $this->jiraIds->cleared(case: $data));
	}//end move()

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
}//end class
