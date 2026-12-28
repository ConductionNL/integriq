<?php

/**
 * Integriq CaseGitHubIdsMigration: moves the GitHub ids of existing dossiq cases onto their contracts.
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
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
 */

declare(strict_types=1);

namespace OCA\Integriq\Command\ContractIds;

use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Pages through every dossiq case. A GitHub case hands its key and address to its inbound
 * `github-issues` contract where that holds none. A case linked by no contract in either
 * direction (written by the hand-written sync, which kept no contracts) gets the inbound
 * contract the flow's contract step would claim for its issue. The case is then saved without
 * `externalReference` and the four GitHub properties, silently, so no flow runs. A published
 * case keeps its outbound contract as it is. A dry run only counts.
 *
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
 */
class CaseGitHubIdsMigration extends ObjectIdsMigration implements CaseIdsMigrationInterface {

	/**
	 * The synchronization of GitHub issues and cases, both directions.
	 */
	public const SYNCHRONIZATION = 'github-issues';

	/**
	 * The log message of a case that kept its ids.
	 */
	protected const KEPT = '[CaseGitHubIdsMigration] A case kept its GitHub ids: ';

	/**
	 * Constructor.
	 *
	 * @param OrObjectService                         $objects   Reads and saves cases.
	 * @param SynchronizationContractServiceInterface $contracts Reads, claims and updates contracts.
	 * @param LoggerInterface                         $logger    Records a case that could not be moved.
	 * @param CaseGitHubIds                           $gitHubIds Reads and clears a case's GitHub ids.
	 */
	public function __construct(
		OrObjectService $objects,
		SynchronizationContractServiceInterface $contracts,
		LoggerInterface $logger,
		private readonly CaseGitHubIds $gitHubIds,
	) {
		parent::__construct(objects: $objects, contracts: $contracts, logger: $logger);
	}//end __construct()

	/**
	 * Move the GitHub ids of every case, or count what a move would do.
	 *
	 * @param boolean $apply False for a dry run.
	 *
	 * @return array<string, int> `scanned`, `githubCases`, `contractsCreated`, `contractsUpdated`, `casesCleared`, `failed`.
	 *
	 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
	 */
	public function run(bool $apply): array {
		$this->apply = $apply;
		$this->counts = ['scanned' => 0, 'githubCases' => 0, 'contractsCreated' => 0, 'contractsUpdated' => 0, 'casesCleared' => 0, 'failed' => 0];
		$this->walk();

		return $this->counts;
	}//end run()

	/**
	 * The inbound contract a case without any gets: the one the flow's contract step would claim.
	 *
	 * @param string                                             $caseUuid The case uuid.
	 * @param array{reference: string, key: string, url: string} $ids      The case's ids.
	 *
	 * @return array<string, mixed> The contract, under its derived uuid.
	 *
	 * @SuppressWarnings(PHPMD.StaticAccess) The flow's contract step derives the uuid through the same static.
	 *
	 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
	 */
	public function newContract(string $caseUuid, array $ids): array {
		return [
			'uuid' => SynchronizationContractService::deriveContractUuid(synchronizationId: self::SYNCHRONIZATION, originId: $ids['reference']),
			'synchronizationId' => self::SYNCHRONIZATION,
			'originId' => $ids['reference'],
			'targetId' => $caseUuid,
			'originKey' => $ids['key'],
			'originUrl' => $ids['url'],
		];
	}//end newContract()

	/**
	 * Every dossiq case.
	 *
	 * @return array{register: string, schema: string}
	 *
	 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
	 */
	protected function where(): array {
		return ['register' => 'dossiq', 'schema' => 'case'];
	}//end where()

	/**
	 * One case; a failure is counted and logged, and the case keeps its ids.
	 *
	 * @param ObjectEntity $object The case.
	 *
	 * @return void
	 *
	 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
	 */
	protected function one(ObjectEntity $object): void {
		$data = ($object->getObject() ?? []);
		$ids = $this->gitHubIds->idsOf(case: $data);
		if ($ids === null) {
			return;
		}

		$this->counts['githubCases']++;
		$uuid = (string)$object->getUuid();
		try {
			$this->link(caseUuid: $uuid, ids: $ids);
			$this->clear(uuid: $uuid, data: $this->gitHubIds->cleared(case: $data));
		} catch (Throwable $exception) {
			$this->failed(exception: $exception, object: ['case' => $uuid]);
		}
	}//end one()

	/**
	 * Make sure a contract links the case to its issue and that an inbound one holds the key and address.
	 *
	 * @param string                                             $caseUuid The case uuid.
	 * @param array{reference: string, key: string, url: string} $ids      The case's ids.
	 *
	 * @return void
	 *
	 * @throws RuntimeException When the issue's contract exists for another case.
	 */
	private function link(string $caseUuid, array $ids): void {
		$inbound = $this->contractsWhere(field: 'targetId', caseUuid: $caseUuid);
		if ($inbound === [] && $this->contractsWhere(field: 'originId', caseUuid: $caseUuid) === []) {
			$this->claimNew(contract: $this->newContract(caseUuid: $caseUuid, ids: $ids), owner: 'case');
			return;
		}

		foreach ($inbound as $contract) {
			$this->updateContract(contract: $contract, update: $this->gitHubIds->contractUpdate(contract: $contract, ids: $ids));
		}
	}//end link()

	/**
	 * The `github-issues` contracts that hold the case uuid in one field.
	 *
	 * @param string $field    `targetId` (inbound) or `originId` (published).
	 * @param string $caseUuid The case uuid.
	 *
	 * @return list<array<string, mixed>> Each contract's data with its `uuid`.
	 */
	private function contractsWhere(string $field, string $caseUuid): array {
		return $this->contractsMatching(
			filters: [$field => $caseUuid, 'synchronizationId' => self::SYNCHRONIZATION],
			syncIds: [self::SYNCHRONIZATION]
		);
	}//end contractsWhere()
}//end class
