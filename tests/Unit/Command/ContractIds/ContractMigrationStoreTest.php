<?php

/**
 * ContractMigrationStoreTest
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
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindTarget;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Pages until a short page, saves silently without RBAC, and finds a synchronization's contracts by slug or uuid.
 *
 * @spec openspec/changes/adopt-external-references/specs/jira-tempo-sync/spec.md#requirement-existing-core-objects-hand-their-external-references-to-their-contracts
 */
final class ContractMigrationStoreTest extends TestCase {

	/**
	 * An entity with a uuid and data.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $uuid, array $data = []): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getUuid')->willReturn($uuid);
		$entity->method('getObject')->willReturn($data);
		return $entity;
	}//end entity()

	/**
	 * A full page is followed by the next one; a short page ends the walk.
	 *
	 * @return void
	 */
	public function testEachReadsPagesUntilAShortOne(): void {
		$objects = $this->createMock(OrObjectService::class);
		$offsets = [];
		$objects->method('findAll')->willReturnCallback(
			function (array $config) use (&$offsets): array {
				$offsets[] = [$config['offset'], $config['filters']];
				$size      = ($config['offset'] === 0) ? ContractMigrationStore::PAGE : 1;
				return ['results' => array_map(fn (int $i): ObjectEntity => $this->entity(uuid: 'e-' . $i), range(1, $size))];
			}
		);

		$store = new ContractMigrationStore(objects: $objects, contracts: $this->createMock(SynchronizationContractServiceInterface::class));
		$seen  = iterator_to_array($store->each(target: new ObjectFindTarget(register: 'humaniq', schema: 'timeEntry')), false);

		$this->assertCount(ContractMigrationStore::PAGE + 1, $seen);
		$filters = ['register' => 'humaniq', 'schema' => 'timeEntry'];
		$this->assertSame([[0, $filters], [ContractMigrationStore::PAGE, $filters]], $offsets);
	}//end testEachReadsPagesUntilAShortOne()

	/**
	 * A save is silent, keeps the given data and names the target and uuid.
	 *
	 * @return void
	 */
	public function testASaveIsSilent(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object, $options, bool $_rbac, bool $_multitenancy): ObjectEntity {
				$this->assertSame(['hours' => 2], $object);
				$this->assertSame('entry-1', $options->uuid);
				$this->assertTrue($options->policy->silent);
				$this->assertSame('timeEntry', $options->target->schema);
				$this->assertFalse($_rbac);
				$this->assertFalse($_multitenancy);
				return $this->entity(uuid: 'entry-1');
			}
		);

		$store = new ContractMigrationStore(objects: $objects, contracts: $this->createMock(SynchronizationContractServiceInterface::class));
		$store->save(
			options: $store->silentSave(target: new ObjectFindTarget(register: 'humaniq', schema: 'timeEntry'), uuid: 'entry-1'),
			data: ['hours' => 2]
		);
	}//end testASaveIsSilent()

	/**
	 * Contracts of the synchronization match by slug or by its uuid; another synchronization's do not.
	 *
	 * @return void
	 */
	public function testContractsMatchTheSynchronizationBySlugOrUuid(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('find')->willReturn($this->entity(uuid: 'sync-uuid'));
		$contracts = $this->createMock(SynchronizationContractServiceInterface::class);
		$contracts->method('findAllObjects')->with(['targetId' => 'entry-1'])->willReturn(
			[
				$this->entity(uuid: 'c-1', data: ['synchronizationId' => 'tempo-worklogs', 'targetId' => 'entry-1']),
				$this->entity(uuid: 'c-2', data: ['synchronizationId' => 'sync-uuid', 'targetId' => 'entry-1']),
				$this->entity(uuid: 'c-3', data: ['synchronizationId' => 'jira-issues', 'targetId' => 'entry-1']),
			]
		);

		$found = (new ContractMigrationStore(objects: $objects, contracts: $contracts))->contractsTargeting(synchronization: 'tempo-worklogs', targetUuid: 'entry-1');

		$this->assertSame(['c-1', 'c-2'], array_column($found, 'uuid'));
	}//end testContractsMatchTheSynchronizationBySlugOrUuid()

	/**
	 * Without a readable synchronization object, only contracts carrying the slug match.
	 *
	 * @return void
	 */
	public function testAnUnreadableSynchronizationMatchesTheSlugOnly(): void {
		$objects = $this->createMock(OrObjectService::class);
		$objects->method('find')->willThrowException(new RuntimeException('gone'));
		$contracts = $this->createMock(SynchronizationContractServiceInterface::class);
		$contracts->method('findAllObjects')->willReturn(
			[
				$this->entity(uuid: 'c-1', data: ['synchronizationId' => 'tempo-worklogs']),
				$this->entity(uuid: 'c-2', data: ['synchronizationId' => 'sync-uuid']),
			]
		);

		$found = (new ContractMigrationStore(objects: $objects, contracts: $contracts))->contractsTargeting(synchronization: 'tempo-worklogs', targetUuid: 'entry-1');

		$this->assertSame(['c-1'], array_column($found, 'uuid'));
	}//end testAnUnreadableSynchronizationMatchesTheSlugOnly()
}//end class
