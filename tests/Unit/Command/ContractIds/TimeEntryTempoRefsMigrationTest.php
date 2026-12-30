<?php

/**
 * TimeEntryTempoRefsMigrationTest
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Command\ContractIds
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://github.com/ConductionNL/integriq
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command\ContractIds;

use OCA\Integriq\Command\ContractIds\ContractMigrationStore;
use OCA\Integriq\Command\ContractIds\TimeEntryTempoRefsMigration;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * A dry run only counts; an apply fills or creates the tempo-worklogs contract and clears the
 * entry silently; an entry without `sourceRef` is left alone; a second run changes nothing.
 *
 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
 */
final class TimeEntryTempoRefsMigrationTest extends TestCase {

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
	 * The migration over these entries and contracts; entries reflect what earlier saves wrote.
	 *
	 * @param array<string, array<string, mixed>>     $entries   Entry data by uuid, updated by saves.
	 * @param list<array<string, mixed>>              $contracts Contract data, each with a `uuid`, updated by claims.
	 * @param OrObjectService                         $objects   The object service mock.
	 * @param SynchronizationContractServiceInterface $store     The contract service mock.
	 *
	 * @return TimeEntryTempoRefsMigration
	 */
	private function migration(array &$entries, array &$contracts, OrObjectService $objects, SynchronizationContractServiceInterface $store): TimeEntryTempoRefsMigration {
		$objects->method('findAll')->willReturnCallback(
			function () use (&$entries): array {
				$found = [];
				foreach ($entries as $uuid => $data) {
					$found[] = $this->entity(uuid: $uuid, data: $data);
				}

				return ['results' => $found];
			}
		);
		$objects->method('find')->willReturn(null);
		$store->method('findAllObjects')->willReturnCallback(
			fn (array $filters = []): array => array_map(
				fn (array $data): ObjectEntity => $this->entity(uuid: (string)$data['uuid'], data: $data),
				array_values(array_filter($contracts, static fn (array $c): bool => array_intersect_assoc($filters, $c) === $filters))
			)
		);

		return new TimeEntryTempoRefsMigration(
			store: new ContractMigrationStore(objects: $objects, contracts: $store),
			contracts: $store,
			logger: new NullLogger()
		);
	}//end migration()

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

		$entries   = [
			'entry-1' => ['hours' => 2, 'sourceRef' => '1001'],
			'entry-2' => ['hours' => 3, 'sourceRef' => '1002'],
			'entry-3' => ['hours' => 1],
		];
		$contracts = [['uuid' => 'c-1', 'synchronizationId' => 'tempo-worklogs', 'originId' => '1001', 'targetId' => 'entry-1']];

		$migration = $this->migration(entries: $entries, contracts: $contracts, objects: $objects, store: $store);
		$counts    = $migration->run(apply: false);

		$this->assertSame(
			['scanned' => 3, 'tempoEntries' => 2, 'contractsCreated' => 1, 'contractsUpdated' => 1, 'entriesCleared' => 2, 'failed' => 0],
			$counts
		);
	}//end testADryRunOnlyCounts()

	/**
	 * A dry run reads whether the contract it would create is taken, and counts that entry as failed as an apply would.
	 *
	 * @return void
	 */
	public function testADryRunCountsATakenWorklogAsFailed(): void {
		$objects = $this->createMock(OrObjectService::class);
		$store   = $this->createMock(SynchronizationContractServiceInterface::class);
		$objects->expects($this->never())->method('saveObject');
		$store->expects($this->never())->method('claim');
		$taken = SynchronizationContractService::deriveContractUuid(synchronizationId: 'tempo-worklogs', originId: '1001');
		$store->expects($this->exactly(2))->method('findObject')->willReturnCallback(
			fn (string|int $id): ?ObjectEntity => match ($id) {
				$taken => $this->entity(uuid: $taken, data: ['targetId' => 'another-entry']),
				default => null,
			}
		);

		$entries   = [
			'entry-1' => ['hours' => 2, 'sourceRef' => '1001'],
			'entry-2' => ['hours' => 3, 'sourceRef' => '1002'],
		];
		$contracts = [];

		$counts = $this->migration(entries: $entries, contracts: $contracts, objects: $objects, store: $store)->run(apply: false);

		$this->assertSame(1, $counts['failed']);
		$this->assertSame(1, $counts['contractsCreated']);
		$this->assertSame(1, $counts['entriesCleared']);
	}//end testADryRunCountsATakenWorklogAsFailed()

	/**
	 * An apply fills the existing contract's key, creates the missing contract and saves each entry silently without `sourceRef` only.
	 *
	 * @return void
	 */
	public function testAnApplyMovesTheWorklogIdAndASecondRunChangesNothing(): void {
		$objects = $this->createMock(OrObjectService::class);
		$store   = $this->createMock(SynchronizationContractServiceInterface::class);

		$entries   = [
			'entry-1' => ['hours' => 2, 'description' => 'Review', 'sourceRef' => '1001'],
			'entry-2' => ['hours' => 3, 'sourceRef' => ' 1002 '],
		];
		$contracts = [['uuid' => 'c-1', 'synchronizationId' => 'tempo-worklogs', 'originId' => '1001', 'targetId' => 'entry-1']];

		$updates = [];
		$store->method('updateFromArray')->willReturnCallback(
			function (string $id, array $object) use (&$updates, &$contracts): array {
				$updates[] = [$id, $object];
				foreach ($contracts as $i => $contract) {
					if ($contract['uuid'] === $id) {
						$contracts[$i] = array_merge($contract, $object);
					}
				}

				return $object;
			}
		);
		$claims = [];
		$store->method('claim')->willReturnCallback(
			function (array $contract) use (&$claims, &$contracts): array {
				$claims[]    = $contract;
				$contracts[] = $contract;
				return $contract;
			}
		);
		$saves = [];
		$objects->method('saveObject')->willReturnCallback(
			function (array $object, $options) use (&$saves, &$entries) {
				$saves[]                      = [$options->uuid, $object, $options->policy->silent];
				$entries[(string)$options->uuid] = $object;
				return $this->createMock(ObjectEntity::class);
			}
		);

		$migration = $this->migration(entries: $entries, contracts: $contracts, objects: $objects, store: $store);
		$counts    = $migration->run(apply: true);

		$this->assertSame(2, $counts['entriesCleared']);
		$this->assertSame([['c-1', ['originKey' => '1001']]], $updates);
		$this->assertSame(
			[[
				'uuid'              => SynchronizationContractService::deriveContractUuid(synchronizationId: 'tempo-worklogs', originId: '1002'),
				'synchronizationId' => 'tempo-worklogs',
				'originId'          => '1002',
				'targetId'          => 'entry-2',
				'originKey'         => '1002',
			]],
			$claims
		);
		$this->assertSame(
			[
				['entry-1', ['hours' => 2, 'description' => 'Review'], true],
				['entry-2', ['hours' => 3], true],
			],
			$saves
		);

		$again = $migration->run(apply: true);
		$this->assertSame(0, $again['entriesCleared']);
		$this->assertSame(0, $again['tempoEntries']);
		$this->assertCount(2, $saves, 'the second run saves nothing');
	}//end testAnApplyMovesTheWorklogIdAndASecondRunChangesNothing()

	/**
	 * A worklog whose contract belongs to another entry keeps the entry as it is and counts a failure.
	 *
	 * @return void
	 */
	public function testAWorklogClaimedByAnotherEntryIsLeftAndCounted(): void {
		$objects = $this->createMock(OrObjectService::class);
		$store   = $this->createMock(SynchronizationContractServiceInterface::class);
		$store->method('claim')->willReturn(null);
		$objects->expects($this->never())->method('saveObject');

		$entries   = ['entry-1' => ['hours' => 2, 'sourceRef' => '1001']];
		$contracts = [];

		$counts = $this->migration(entries: $entries, contracts: $contracts, objects: $objects, store: $store)->run(apply: true);

		$this->assertSame(1, $counts['failed']);
		$this->assertSame(0, $counts['entriesCleared']);
	}//end testAWorklogClaimedByAnotherEntryIsLeftAndCounted()
}//end class
