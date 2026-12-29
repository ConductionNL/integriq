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
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\SavePolicy;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use Override;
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
class CaseGitHubIdsMigration implements ExternalReferenceMigration {

	/**
	 * The synchronization of GitHub issues and cases, both directions.
	 */
	public const SYNCHRONIZATION = 'github-issues';

	/**
	 * Cases read per page.
	 */
	private const PAGE = 200;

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
	 * @param SynchronizationContractServiceInterface $contracts Reads, claims and updates contracts.
	 * @param LoggerInterface                         $logger    Records a case that could not be moved.
	 * @param CaseGitHubIds                           $gitHubIds Reads and clears a case's GitHub ids.
	 */
	public function __construct(
		private readonly OrObjectService $objects,
		private readonly SynchronizationContractServiceInterface $contracts,
		private readonly LoggerInterface $logger,
		private readonly CaseGitHubIds $gitHubIds,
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
		return 'dossiq case (GitHub)';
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
		return ($counts['contractsCreated'] ?? 0);
	}//end withoutContract()


	/**
	 * Move the GitHub ids of every case, or count what a move would do.
	 *
	 * @param boolean $apply False for a dry run.
	 *
	 * @return array<string, int> `scanned`, `githubCases`, `contractsCreated`, `contractsUpdated`, `casesCleared`, `failed`.
	 *
	 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
	 */
	#[Override]
	public function run(bool $apply): array {
		$this->apply = $apply;
		$this->counts = ['scanned' => 0, 'githubCases' => 0, 'contractsCreated' => 0, 'contractsUpdated' => 0, 'casesCleared' => 0, 'failed' => 0];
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
	 * One case; a failure is counted and logged, and the case keeps its ids.
	 *
	 * @param ObjectEntity $case The case.
	 *
	 * @return void
	 */
	private function one(ObjectEntity $case): void {
		$data = ($case->getObject() ?? []);
		$ids = $this->gitHubIds->idsOf(case: $data);
		if ($ids === null) {
			return;
		}

		$this->counts['githubCases']++;
		$uuid = (string)$case->getUuid();
		try {
			$this->link(caseUuid: $uuid, ids: $ids);
			if ($this->apply === true) {
				$this->save(uuid: $uuid, data: $this->gitHubIds->cleared(case: $data));
			}

			$this->counts['casesCleared']++;
		} catch (Throwable $exception) {
			$this->counts['failed']++;
			$this->logger->error(
				'[CaseGitHubIdsMigration] A case kept its GitHub ids: ' . $exception->getMessage(),
				['case' => $uuid, 'exception' => $exception]
			);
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
			if ($this->apply === true && $this->contracts->claim(contract: $this->newContract(caseUuid: $caseUuid, ids: $ids)) === null) {
				throw new RuntimeException('Issue ' . $ids['reference'] . ' already has a github-issues contract for another case.');
			}

			$this->counts['contractsCreated']++;
			return;
		}

		foreach ($inbound as $contract) {
			$update = $this->gitHubIds->contractUpdate(contract: $contract, ids: $ids);
			if ($update !== [] && $this->apply === true) {
				$this->contracts->updateFromArray(id: (string)$contract['uuid'], object: $update);
			}

			$this->counts['contractsUpdated'] += (int)($update !== []);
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
		$found = [];
		foreach ($this->contracts->findAllObjects(filters: [$field => $caseUuid, 'synchronizationId' => self::SYNCHRONIZATION]) as $contract) {
			$data = ($contract->getObject() ?? []);
			if ((string)($data['synchronizationId'] ?? '') === self::SYNCHRONIZATION) {
				$found[] = array_merge($data, ['uuid' => (string)$contract->getUuid()]);
			}
		}

		return $found;
	}//end contractsWhere()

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
	 * @param array<string, mixed> $data The case data without its GitHub ids.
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
