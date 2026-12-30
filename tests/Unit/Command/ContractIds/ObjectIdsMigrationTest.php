<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Command\ContractIds;

use OCA\Integriq\Command\ContractIds\ObjectIdsMigration;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * The shared walk, contract and counting steps every ids migration builds on.
 *
 * @spec openspec/changes/github-ids-on-contracts/specs/issue-tracker-sync/spec.md#requirement-existing-github-cases-hand-their-ids-to-their-contracts
 */
#[CoversClass(\OCA\Integriq\Command\ContractIds\ObjectIdsMigration::class)]
final class ObjectIdsMigrationTest extends TestCase {

	/**
	 * An entity with a uuid and data.
	 *
	 * @param string               $uuid The uuid.
	 * @param array<string, mixed> $data The data.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $uuid, array $data=[]): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getUuid')->willReturn($uuid);
		$entity->method('getObject')->willReturn($data);

		return $entity;
	}//end entity()

	/**
	 * A migration with two objects to a page, which records the objects it was given and lets the tests drive its steps.
	 *
	 * @param OrObjectService                          $objects   The object service.
	 * @param SynchronizationContractServiceInterface $contracts The contract service.
	 * @param LoggerInterface                          $logger    The logger.
	 * @param bool                                     $apply     Whether it writes.
	 *
	 * @return ObjectIdsMigration
	 */
	private function migration(OrObjectService $objects, SynchronizationContractServiceInterface $contracts, LoggerInterface $logger, bool $apply): ObjectIdsMigration {
		return new class($objects, $contracts, $logger, $apply) extends ObjectIdsMigration {

			protected const PAGE = 2;

			public array $seen = [];

			public function __construct(OrObjectService $objects, SynchronizationContractServiceInterface $contracts, LoggerInterface $logger, bool $apply) {
				parent::__construct($objects, $contracts, $logger);
				$this->apply  = $apply;
				$this->counts = ['scanned' => 0, 'contractsUpdated' => 0, 'contractsCreated' => 0, 'casesCleared' => 0, 'failed' => 0];
			}

			protected function where(): array {
				return ['register' => 'cases', 'schema' => 'case'];
			}

			protected function one(ObjectEntity $object): void {
				$this->seen[] = $object->getUuid();
			}

			public function run(): array {
				$this->walk();
				return $this->counts;
			}

			public function matching(array $filters, array $syncIds): array {
				return $this->contractsMatching(filters: $filters, syncIds: $syncIds);
			}

			public function update(array $contract, array $update): array {
				$this->updateContract(contract: $contract, update: $update);
				return $this->counts;
			}

			public function claim(array $contract, string $owner): array {
				$this->claimNew(contract: $contract, owner: $owner);
				return $this->counts;
			}

			public function wipe(string $uuid, array $data): array {
				$this->clear(uuid: $uuid, data: $data);
				return $this->counts;
			}

			public function fail(\Throwable $exception, array $object): array {
				$this->failed(exception: $exception, object: $object);
				return $this->counts;
			}
		};
	}//end migration()

	/**
	 * The walk reads page after page until a page comes back short, and hands every object to the step.
	 *
	 * @return void
	 */
	public function testTheWalkReadsPagesUntilOneComesBackShort(): void {
		$objects = $this->createMock(OrObjectService::class);
		$offsets = [];
		$pages   = [
			0 => [$this->entity('a'), $this->entity('b')],
			2 => [$this->entity('c')],
		];
		$objects->method('findAll')->willReturnCallback(
			function (array $config) use (&$offsets, $pages): array {
				$offsets[] = $config['offset'];
				$this->assertSame(['register' => 'cases', 'schema' => 'case'], $config['filters']);
				$this->assertSame(2, $config['limit']);
				return ['results' => $pages[$config['offset']]];
			}
		);

		$migration = $this->migration($objects, $this->createMock(SynchronizationContractServiceInterface::class), $this->createMock(LoggerInterface::class), false);
		$counts    = $migration->run();

		$this->assertSame([0, 2], $offsets);
		$this->assertSame(['a', 'b', 'c'], $migration->seen);
		$this->assertSame(3, $counts['scanned']);
	}//end testTheWalkReadsPagesUntilOneComesBackShort()

	/**
	 * Only contracts of the named synchronizations come back, each with its uuid added.
	 *
	 * @return void
	 */
	public function testOnlyContractsOfTheNamedSynchronizationsComeBack(): void {
		$contracts = $this->createMock(SynchronizationContractServiceInterface::class);
		$contracts->expects($this->once())->method('findAllObjects')->with(['originId' => '7'])->willReturn(
			[
				$this->entity('c1', ['synchronizationId' => 'sync-a', 'originId' => '7']),
				$this->entity('c2', ['synchronizationId' => 'sync-z', 'originId' => '7']),
				$this->entity('c3', ['originId' => '7']),
			]
		);

		$migration = $this->migration($this->createMock(OrObjectService::class), $contracts, $this->createMock(LoggerInterface::class), false);

		$this->assertSame(
			[['synchronizationId' => 'sync-a', 'originId' => '7', 'uuid' => 'c1']],
			$migration->matching(['originId' => '7'], ['sync-a'])
		);
	}//end testOnlyContractsOfTheNamedSynchronizationsComeBack()

	/**
	 * A dry run counts an update without writing it; an apply writes it; an empty update is neither.
	 *
	 * @return void
	 */
	public function testAnUpdateIsCountedAlwaysAndWrittenOnlyOnApply(): void {
		$dry = $this->createMock(SynchronizationContractServiceInterface::class);
		$dry->expects($this->never())->method('updateFromArray');
		$counts = $this->migration($this->createMock(OrObjectService::class), $dry, $this->createMock(LoggerInterface::class), false)
			->update(['uuid' => 'c1'], ['originId' => '7']);
		$this->assertSame(1, $counts['contractsUpdated']);

		$applied = $this->createMock(SynchronizationContractServiceInterface::class);
		$applied->expects($this->once())->method('updateFromArray')->with('c1', ['originId' => '7'])->willReturn([]);
		$counts = $this->migration($this->createMock(OrObjectService::class), $applied, $this->createMock(LoggerInterface::class), true)
			->update(['uuid' => 'c1'], ['originId' => '7']);
		$this->assertSame(1, $counts['contractsUpdated']);

		$none = $this->createMock(SynchronizationContractServiceInterface::class);
		$none->expects($this->never())->method('updateFromArray');
		$counts = $this->migration($this->createMock(OrObjectService::class), $none, $this->createMock(LoggerInterface::class), true)
			->update(['uuid' => 'c1'], []);
		$this->assertSame(0, $counts['contractsUpdated']);
	}//end testAnUpdateIsCountedAlwaysAndWrittenOnlyOnApply()

	/**
	 * A new contract is claimed only on apply, and a claim another case already holds stops the run with a clear message.
	 *
	 * @return void
	 */
	public function testANewContractIsClaimedOnlyOnApplyAndARefusedClaimStops(): void {
		$contract = ['originId' => '7', 'synchronizationId' => 'sync-a'];

		$dry = $this->createMock(SynchronizationContractServiceInterface::class);
		$dry->expects($this->never())->method('claim');
		$counts = $this->migration($this->createMock(OrObjectService::class), $dry, $this->createMock(LoggerInterface::class), false)->claim($contract, 'case');
		$this->assertSame(1, $counts['contractsCreated']);

		$applied = $this->createMock(SynchronizationContractServiceInterface::class);
		$applied->expects($this->once())->method('claim')->with($contract)->willReturn(['uuid' => 'new']);
		$counts = $this->migration($this->createMock(OrObjectService::class), $applied, $this->createMock(LoggerInterface::class), true)->claim($contract, 'case');
		$this->assertSame(1, $counts['contractsCreated']);

		$refused = $this->createMock(SynchronizationContractServiceInterface::class);
		$refused->method('claim')->willReturn(null);
		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage('Issue 7 already has a sync-a contract for another case.');
		$this->migration($this->createMock(OrObjectService::class), $refused, $this->createMock(LoggerInterface::class), true)->claim($contract, 'case');
	}//end testANewContractIsClaimedOnlyOnApplyAndARefusedClaimStops()

	/**
	 * Clearing an object is counted always and saved silently, by uuid, in the migration's own register and schema, only on apply.
	 *
	 * @return void
	 */
	public function testClearingIsCountedAlwaysAndSavedSilentlyOnlyOnApply(): void {
		$dry = $this->createMock(OrObjectService::class);
		$dry->expects($this->never())->method('saveObject');
		$counts = $this->migration($dry, $this->createMock(SynchronizationContractServiceInterface::class), $this->createMock(LoggerInterface::class), false)
			->wipe('o1', ['title' => 'x']);
		$this->assertSame(1, $counts['casesCleared']);

		$applied = $this->createMock(OrObjectService::class);
		$applied->expects($this->once())->method('saveObject')->willReturnCallback(
			function (array $object, $options): ObjectEntity {
				$this->assertSame(['title' => 'x'], $object);
				$this->assertSame('o1', $options->uuid);
				$this->assertTrue($options->policy->silent);
				$this->assertSame('cases', $options->target->register);
				$this->assertSame('case', $options->target->schema);
				return $this->createMock(ObjectEntity::class);
			}
		);
		$counts = $this->migration($applied, $this->createMock(SynchronizationContractServiceInterface::class), $this->createMock(LoggerInterface::class), true)
			->wipe('o1', ['title' => 'x']);
		$this->assertSame(1, $counts['casesCleared']);
	}//end testClearingIsCountedAlwaysAndSavedSilentlyOnlyOnApply()

	/**
	 * An object that fails is counted and logged with its reason and left as it was.
	 *
	 * @return void
	 */
	public function testAFailureIsCountedAndLoggedWithItsReason(): void {
		$exception = new RuntimeException('boom');
		$logger    = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error')->with(
			'[ObjectIdsMigration] An object kept its ids: boom',
			['uuid' => 'o1', 'exception' => $exception]
		);

		$counts = $this->migration($this->createMock(OrObjectService::class), $this->createMock(SynchronizationContractServiceInterface::class), $logger, true)
			->fail($exception, ['uuid' => 'o1']);

		$this->assertSame(1, $counts['failed']);
	}//end testAFailureIsCountedAndLoggedWithItsReason()
}//end class
