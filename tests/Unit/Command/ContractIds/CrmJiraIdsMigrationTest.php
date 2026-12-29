<?php

/**
 * Unit tests for CrmJiraIdsMigration: existing leads and tickets hand their Jira key to their contracts.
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

use OCA\Integriq\Command\ContractIds\CrmJiraIdsMigration;
use OCA\Integriq\Command\ContractIds\JiraIssueLookup;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A dry run only counts; an apply fills the contract and clears the object silently; an object without a contract is left alone.
 *
 * @spec openspec/changes/crm-ids-on-contracts/specs/jira-tempo-sync/spec.md#requirement-existing-leads-and-tickets-are-cleaned
 */
final class CrmJiraIdsMigrationTest extends TestCase {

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
	 * The migration over these leads and contracts (by target uuid); tickets are empty.
	 *
	 * @param array<string, array<string, mixed>>       $leads     Lead data by uuid.
	 * @param array<string, list<array<string, mixed>>> $contracts Contract data by target uuid, each with a `uuid`.
	 * @param OrObjectService                           $objects   The object service mock.
	 * @param SynchronizationContractServiceInterface   $store     The contract service mock.
	 * @param array<string, array{id: string, site: string}> $issues What Jira gives per key.
	 *
	 * @return CrmJiraIdsMigration
	 */
	private function migration(array $leads, array $contracts, OrObjectService $objects, SynchronizationContractServiceInterface $store, array $issues=[]): CrmJiraIdsMigration {
		$entities = [];
		foreach ($leads as $uuid => $data) {
			$entities[] = $this->entity(uuid: $uuid, data: $data);
		}

		$objects->method('findAll')->willReturnCallback(
			static fn (...$args): array => ['results' => (($args[0]['filters']['schema'] ?? '') === 'lead' ? $entities : [])]
		);
		$store->method('findAllObjects')->willReturnCallback(
			fn (array $filters = []): array => array_map(
				fn (array $data): ObjectEntity => $this->entity(uuid: (string)$data['uuid'], data: $data),
				($contracts[(string)($filters['targetId'] ?? '')] ?? [])
			)
		);

		$lookup = $this->createMock(JiraIssueLookup::class);
		$lookup->method('find')->willReturnCallback(static fn (string $key): ?array => ($issues[$key] ?? null));

		return new CrmJiraIdsMigration(objects: $objects, contracts: $store, issues: $lookup, logger: new NullLogger());
	}//end migration()

	/**
	 * Only a Jira key is read, and clearing removes the two fields and nothing else.
	 *
	 * @return void
	 */
	public function testOnlyTheJiraKeyIsReadAndClearedAlone(): void {
		$migration = $this->migration(leads: [], contracts: [], objects: $this->createMock(OrObjectService::class), store: $this->createMock(SynchronizationContractServiceInterface::class));

		$this->assertSame('AQ-7', $migration->keyOf(data: ['externalSystem' => 'jira', 'externalKey' => ' AQ-7 ']));
		$this->assertNull($migration->keyOf(data: ['externalSystem' => 'github', 'externalKey' => 'o/r#5']));
		$this->assertNull($migration->keyOf(data: ['externalSystem' => 'jira', 'externalKey' => '']));
		$this->assertNull($migration->keyOf(data: ['title' => 'A lead of our own']));

		$this->assertSame(
			['title' => 'Lead', 'stage' => 'new'],
			$migration->cleared(data: ['title' => 'Lead', 'externalSystem' => 'jira', 'externalKey' => 'AQ-7', 'stage' => 'new'])
		);
	}//end testOnlyTheJiraKeyIsReadAndClearedAlone()

	/**
	 * A contract keeps a key or address it already holds; the address needs a site.
	 *
	 * @return void
	 */
	public function testAContractKeepsWhatItHolds(): void {
		$migration = $this->migration(leads: [], contracts: [], objects: $this->createMock(OrObjectService::class), store: $this->createMock(SynchronizationContractServiceInterface::class));

		$this->assertSame(
			['originKey' => 'AQ-7', 'originUrl' => 'https://example.atlassian.net/browse/AQ-7'],
			$migration->contractUpdate(contract: [], ids: ['key' => 'AQ-7', 'site' => 'https://example.atlassian.net/'])
		);
		$this->assertSame(['originKey' => 'AQ-7'], $migration->contractUpdate(contract: ['originUrl' => 'https://x/browse/AQ-7'], ids: ['key' => 'AQ-7', 'site' => 'https://x']));
		$this->assertSame(['originKey' => 'AQ-7'], $migration->contractUpdate(contract: [], ids: ['key' => 'AQ-7', 'site' => '']));
		$this->assertSame([], $migration->contractUpdate(contract: ['originKey' => 'AQ-7', 'originUrl' => 'u'], ids: ['key' => 'AQ-7', 'site' => 'https://x']));
	}//end testAContractKeepsWhatItHolds()

	/**
	 * A dry run counts and writes nothing.
	 *
	 * @return void
	 */
	public function testADryRunOnlyCounts(): void {
		$objects = $this->createMock(OrObjectService::class);
		$store   = $this->createMock(SynchronizationContractServiceInterface::class);
		$objects->expects($this->never())->method('saveObject');
		$store->expects($this->never())->method('persist');

		$leads     = ['lead-1' => ['externalSystem' => 'jira', 'externalKey' => 'AQ-7'], 'lead-2' => ['title' => 'Own lead']];
		$contracts = ['lead-1' => [['uuid' => 'c-1', 'synchronizationId' => 'crm-issues']]];
		$counts    = $this->migration(leads: $leads, contracts: $contracts, objects: $objects, store: $store)->run(apply: false, site: 'https://x');

		$this->assertSame(['scanned' => 2, 'jiraObjects' => 1, 'noContract' => 0, 'contractsCreated' => 0, 'contractsUpdated' => 1, 'objectsCleared' => 1, 'failed' => 0], $counts);
	}//end testADryRunOnlyCounts()

	/**
	 * An apply fills the contract and saves the lead silently without the Jira fields; a lead without a contract keeps them.
	 *
	 * @return void
	 */
	public function testAnApplyMovesTheKeyAndLeavesAnUncontractedLeadAlone(): void {
		$objects = $this->createMock(OrObjectService::class);
		$store   = $this->createMock(SynchronizationContractServiceInterface::class);
		$store->expects($this->once())->method('persist')->with(
			$this->callback(static fn (array $contract): bool => $contract['uuid'] === 'c-1' && $contract['originKey'] === 'AQ-7' && $contract['originUrl'] === 'https://x/browse/AQ-7')
		)->willReturn([]);
		$objects->expects($this->once())->method('saveObject')->with(
			$this->identicalTo(['title' => 'Lead'])
		);

		$leads     = [
			'lead-1' => ['title' => 'Lead', 'externalSystem' => 'jira', 'externalKey' => 'AQ-7'],
			'lead-2' => ['title' => 'Lonely', 'externalSystem' => 'jira', 'externalKey' => 'AQ-8'],
		];
		$contracts = ['lead-1' => [['uuid' => 'c-1', 'synchronizationId' => 'crm-issues'], ['uuid' => 'c-9', 'synchronizationId' => 'jira-issues']]];
		$counts    = $this->migration(leads: $leads, contracts: $contracts, objects: $objects, store: $store)->run(apply: true, site: 'https://x');

		$this->assertSame(['scanned' => 2, 'jiraObjects' => 2, 'noContract' => 1, 'contractsCreated' => 0, 'contractsUpdated' => 1, 'objectsCleared' => 1, 'failed' => 0], $counts);
	}//end testAnApplyMovesTheKeyAndLeavesAnUncontractedLeadAlone()

	/**
	 * A lead written before the flow kept contracts gets the contract the flow would claim for its issue.
	 *
	 * @return void
	 */
	public function testALeadWithoutAContractGetsTheOneTheFlowWouldClaim(): void {
		$objects = $this->createMock(OrObjectService::class);
		$store   = $this->createMock(SynchronizationContractServiceInterface::class);
		$store->expects($this->never())->method('persist');
		$store->expects($this->once())->method('claim')->with(
			$this->identicalTo(
				[
					'uuid' => SynchronizationContractService::deriveContractUuid(synchronizationId: 'crm-issues', originId: '10042'),
					'synchronizationId' => 'crm-issues',
					'originId' => '10042',
					'targetId' => 'lead-1',
					'originKey' => 'AQ-7',
					'originUrl' => 'https://example.atlassian.net/browse/AQ-7',
				]
			)
		)->willReturn(['uuid' => 'new']);
		$objects->expects($this->once())->method('saveObject')->with($this->identicalTo(['title' => 'Lead']));

		$leads  = [
			'lead-1' => ['title' => 'Lead', 'externalSystem' => 'jira', 'externalKey' => 'AQ-7'],
			'lead-2' => ['title' => 'Gone', 'externalSystem' => 'jira', 'externalKey' => 'AQ-9'],
		];
		$issues = ['AQ-7' => ['id' => '10042', 'site' => 'https://example.atlassian.net']];
		$counts = $this->migration(leads: $leads, contracts: [], objects: $objects, store: $store, issues: $issues)->run(apply: true, site: '');

		$this->assertSame(['scanned' => 2, 'jiraObjects' => 2, 'noContract' => 1, 'contractsCreated' => 1, 'contractsUpdated' => 0, 'objectsCleared' => 1, 'failed' => 0], $counts);
	}//end testALeadWithoutAContractGetsTheOneTheFlowWouldClaim()

	/**
	 * A dry run creates no contract, and a claim that loses to a contract of another object fails the lead.
	 *
	 * @return void
	 */
	public function testADryRunCreatesNothingAndALostClaimFails(): void {
		$leads  = ['lead-1' => ['title' => 'Lead', 'externalSystem' => 'jira', 'externalKey' => 'AQ-7']];
		$issues = ['AQ-7' => ['id' => '10042', 'site' => '']];

		$objects = $this->createMock(OrObjectService::class);
		$store   = $this->createMock(SynchronizationContractServiceInterface::class);
		$store->expects($this->never())->method('claim');
		$objects->expects($this->never())->method('saveObject');
		$counts = $this->migration(leads: $leads, contracts: [], objects: $objects, store: $store, issues: $issues)->run(apply: false, site: '');
		$this->assertSame(1, $counts['contractsCreated']);
		$this->assertSame(1, $counts['objectsCleared']);

		$objects = $this->createMock(OrObjectService::class);
		$store   = $this->createMock(SynchronizationContractServiceInterface::class);
		$store->method('claim')->willReturn(null);
		$objects->expects($this->never())->method('saveObject');
		$counts = $this->migration(leads: $leads, contracts: [], objects: $objects, store: $store, issues: $issues)->run(apply: true, site: '');
		$this->assertSame(1, $counts['failed']);
		$this->assertSame(0, $counts['objectsCleared']);
	}//end testADryRunCreatesNothingAndALostClaimFails()
}//end class
