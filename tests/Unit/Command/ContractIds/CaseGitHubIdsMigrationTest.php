<?php

/**
 * Unit tests for CaseGitHubIdsMigration and CaseGitHubIds: existing GitHub cases hand their ids to their contracts.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Command\ContractIds
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command\ContractIds;

use OCA\Integriq\Command\ContractIds\CaseGitHubIds;
use OCA\Integriq\Command\ContractIds\CaseGitHubIdsMigration;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A dry run only counts; an apply fills or creates the contract and clears the case silently; Jira cases are left alone.
 *
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
 */
final class CaseGitHubIdsMigrationTest extends TestCase {

	private const REFERENCE = 'github:example-org/example-repo#7';

	/**
	 * An entity with a uuid and data.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $uuid, array $data): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getUuid')->willReturn($uuid);
		$entity->method('getObject')->willReturn($data);
		return $entity;
	}//end entity()

	/**
	 * A GitHub case as the package wrote it before the move.
	 *
	 * @return array<string, mixed>
	 */
	private static function gitHubCase(): array {
		return [
			'title'             => 'Fix the login',
			'externalReference' => self::REFERENCE,
			'properties'        => [
				['name' => 'externeSleutel', 'value' => self::REFERENCE],
				['name' => 'repository', 'value' => 'Example-Org/example-repo'],
				['name' => 'issueNummer', 'value' => '7'],
				['name' => 'issueUrl', 'value' => 'https://github.com/Example-Org/example-repo/issues/7'],
				['name' => 'trackerStatus', 'value' => 'open'],
			],
		];
	}//end gitHubCase()

	/**
	 * The migration over these cases and contracts.
	 *
	 * @param array<string, array<string, mixed>>     $cases     Case data by uuid.
	 * @param list<array<string, mixed>>              $contracts Contract data, each with a `uuid`.
	 * @param OrObjectService                         $objects   The object service mock.
	 * @param SynchronizationContractServiceInterface $store     The contract service mock.
	 *
	 * @return CaseGitHubIdsMigration
	 */
	private function migration(array $cases, array $contracts, OrObjectService $objects, SynchronizationContractServiceInterface $store): CaseGitHubIdsMigration {
		$entities = [];
		foreach ($cases as $uuid => $data) {
			$entities[] = $this->entity(uuid: $uuid, data: $data);
		}

		$objects->method('findAll')->willReturn(['results' => $entities]);
		$store->method('findAllObjects')->willReturnCallback(
			fn (array $filters = []): array => array_map(
				fn (array $data): ObjectEntity => $this->entity(uuid: (string)$data['uuid'], data: $data),
				array_values(array_filter($contracts, static fn (array $c): bool => array_intersect_assoc($filters, $c) === $filters))
			)
		);

		return new CaseGitHubIdsMigration(objects: $objects, contracts: $store, logger: new NullLogger(), gitHubIds: new CaseGitHubIds());
	}//end migration()

	/**
	 * A GitHub case gives its reference, key and address; a Jira case and an own case give none; clearing removes only the GitHub ids.
	 *
	 * @return void
	 */
	public function testOnlyAGitHubCaseIsReadAndClearedAlone(): void {
		$ids = new CaseGitHubIds();
		$this->assertSame(
			['reference' => self::REFERENCE, 'key' => 'Example-Org/example-repo#7', 'url' => 'https://github.com/Example-Org/example-repo/issues/7'],
			$ids->idsOf(case: self::gitHubCase())
		);
		$this->assertSame(
			['reference' => self::REFERENCE, 'key' => 'example-org/example-repo#7', 'url' => 'https://github.com/example-org/example-repo/issues/7'],
			$ids->idsOf(case: ['properties' => [['name' => 'externeSleutel', 'value' => self::REFERENCE]]])
		);
		$this->assertNull($ids->idsOf(case: ['properties' => [['name' => 'externeSleutel', 'value' => 'CON-42']]]));
		$this->assertNull($ids->idsOf(case: ['title' => 'Own case']));

		$this->assertSame(
			['title' => 'Fix the login', 'properties' => [['name' => 'trackerStatus', 'value' => 'open']]],
			$ids->cleared(case: self::gitHubCase())
		);
		$this->assertSame(['originUrl' => 'u'], $ids->contractUpdate(contract: ['originKey' => 'k'], ids: ['reference' => 'r', 'key' => 'k2', 'url' => 'u']));
	}//end testOnlyAGitHubCaseIsReadAndClearedAlone()

	/**
	 * A dry run counts and writes nothing.
	 *
	 * @return void
	 */
	public function testADryRunOnlyCounts(): void {
		$objects = $this->createMock(OrObjectService::class);
		$store   = $this->createMock(SynchronizationContractServiceInterface::class);
		$objects->expects($this->never())->method('saveObject');
		$store->expects($this->never())->method('claim');
		$store->expects($this->never())->method('updateFromArray');

		$cases     = ['case-1' => self::gitHubCase(), 'case-2' => self::gitHubCase(), 'case-3' => ['title' => 'Own']];
		$contracts = [['uuid' => 'c-1', 'synchronizationId' => 'github-issues', 'originId' => self::REFERENCE, 'targetId' => 'case-1']];
		$counts    = $this->migration(cases: $cases, contracts: $contracts, objects: $objects, store: $store)->run(apply: false);

		$this->assertSame(['scanned' => 3, 'githubCases' => 2, 'contractsCreated' => 1, 'contractsUpdated' => 1, 'casesCleared' => 2, 'failed' => 0], $counts);
	}//end testADryRunOnlyCounts()

	/**
	 * An apply fills the inbound contract, creates the one a contract-less case lacks, leaves a published case's contract, and clears every case silently.
	 *
	 * @return void
	 */
	public function testAnApplyMovesTheIds(): void {
		$objects = $this->createMock(OrObjectService::class);
		$store   = $this->createMock(SynchronizationContractServiceInterface::class);
		$store->expects($this->once())->method('updateFromArray')->with(
			'c-1',
			['originKey' => 'Example-Org/example-repo#7', 'originUrl' => 'https://github.com/Example-Org/example-repo/issues/7']
		)->willReturn([]);
		$store->expects($this->once())->method('claim')->with(
			$this->identicalTo(
				[
					'uuid' => SynchronizationContractService::deriveContractUuid(synchronizationId: 'github-issues', originId: self::REFERENCE),
					'synchronizationId' => 'github-issues',
					'originId' => self::REFERENCE,
					'targetId' => 'case-2',
					'originKey' => 'Example-Org/example-repo#7',
					'originUrl' => 'https://github.com/Example-Org/example-repo/issues/7',
				]
			)
		)->willReturn(['uuid' => 'new']);
		$cleared = (new CaseGitHubIds())->cleared(case: self::gitHubCase());
		$objects->expects($this->exactly(3))->method('saveObject')->with($this->identicalTo($cleared));

		$cases     = ['case-1' => self::gitHubCase(), 'case-2' => self::gitHubCase(), 'case-3' => self::gitHubCase()];
		$contracts = [
			['uuid' => 'c-1', 'synchronizationId' => 'github-issues', 'originId' => self::REFERENCE, 'targetId' => 'case-1'],
			['uuid' => 'c-3', 'synchronizationId' => 'github-issues', 'originId' => 'case-3', 'targetId' => self::REFERENCE],
			['uuid' => 'c-9', 'synchronizationId' => 'jira-issues', 'originId' => '10082', 'targetId' => 'case-2'],
		];
		$counts = $this->migration(cases: $cases, contracts: $contracts, objects: $objects, store: $store)->run(apply: true);

		$this->assertSame(['scanned' => 3, 'githubCases' => 3, 'contractsCreated' => 1, 'contractsUpdated' => 1, 'casesCleared' => 3, 'failed' => 0], $counts);
	}//end testAnApplyMovesTheIds()

	/**
	 * A claim lost to a contract of another case fails the case, which keeps its ids.
	 *
	 * @return void
	 */
	public function testALostClaimFails(): void {
		$objects = $this->createMock(OrObjectService::class);
		$store   = $this->createMock(SynchronizationContractServiceInterface::class);
		$store->method('claim')->willReturn(null);
		$objects->expects($this->never())->method('saveObject');

		$counts = $this->migration(cases: ['case-1' => self::gitHubCase()], contracts: [], objects: $objects, store: $store)->run(apply: true);

		$this->assertSame(1, $counts['failed']);
		$this->assertSame(0, $counts['casesCleared']);
	}//end testALostClaimFails()

	/**
	 * The combined adopt-external-refs command reads the label, the changed count and the count without a contract from this migration.
	 *
	 * @return void
	 */
	public function testItReportsToTheCombinedCommand(): void {
		$migration = new CaseGitHubIdsMigration(objects: $this->createMock(OrObjectService::class), contracts: $this->createMock(SynchronizationContractServiceInterface::class), logger: new NullLogger(), gitHubIds: new CaseGitHubIds());
		$counts    = ['casesCleared' => 5, 'contractsCreated' => 2, 'failed' => 0];

		$this->assertSame('dossiq case (GitHub)', $migration->label());
		$this->assertSame(5, $migration->changed(counts: $counts));
		$this->assertSame(2, $migration->withoutContract(counts: $counts));
		$this->assertSame(0, $migration->changed(counts: []));
	}//end testItReportsToTheCombinedCommand()
}//end class
