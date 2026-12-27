<?php

/**
 * Integriq — record ownership read tests.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Ownership
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Ownership;

use OCA\Integriq\Service\Ownership\OwnershipReadFailed;
use OCA\Integriq\Service\Ownership\OwnershipState;
use OCA\Integriq\Service\Ownership\RecordOwnershipService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * REQ-SOR-001 and REQ-SOR-006: one read, and it never guesses.
 *
 * @spec openspec/specs/source-owned-records/spec.md#requirement-a-record-maintained-from-a-source-says-who-owns-it-req-sor-001
 */
class RecordOwnershipServiceTest extends TestCase {
	/**
	 * Build the service over canned contract and synchronisation rows.
	 *
	 * @param array<int,array<string,mixed>> $contracts The contract rows.
	 * @param array<int,array<string,mixed>> $synchronizations The synchronisation rows.
	 *
	 * @return RecordOwnershipService The service under test.
	 */
	private function service(array $contracts, array $synchronizations = []): RecordOwnershipService {
		$objectService = $this->createMock(OrObjectService::class);
		$objectService->method('findAll')->willReturnCallback(
			function (array $config) use ($contracts, $synchronizations): array {
				$schema = ($config['filters']['schema'] ?? '');
				$rows = ($schema === 'synchronization_contract' ? $contracts : $synchronizations);

				return ['results' => array_map(fn (array $row): ObjectEntity => $this->entity($row), $rows)];
			}
		);

		return new RecordOwnershipService($objectService, $this->createMock(LoggerInterface::class));
	}//end service()

	/**
	 * An object entity double answering with one row.
	 *
	 * @param array<string,mixed> $row The row.
	 *
	 * @return ObjectEntity The double.
	 */
	private function entity(array $row): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getObject')->willReturn($row);

		return $entity;
	}//end entity()

	/**
	 * A person mirrored from the BRP says the BRP owns it, and carries the
	 * identifier and the last-seen timestamp.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#scenario-a-person-mirrored-from-the-brp-says-the-brp-owns-it
	 * @spec openspec/specs/source-owned-records/spec.md#scenario-dossiq-renders-a-party-as-the-registrys
	 */
	public function testASourceOwnedRecordNamesItsSourceAndIdentifier(): void {
		$service = $this->service(
			[
				[
					'targetId' => 'obj-1',
					'synchronizationId' => 'sync-1',
					'originId' => '999993653',
					'sourceLastSeen' => '2026-09-18T08:00:00+00:00',
				],
			],
			[['uuid' => 'sync-1', 'name' => 'BRP personen', 'sourceId' => 'brp-haalcentraal', 'sourceConfig' => []]]
		);

		$answer = $service->forObject('obj-1')->toArray();

		$this->assertSame(OwnershipState::MODE_SOURCE, $answer['mode']);
		$this->assertSame('brp-haalcentraal', $answer['source']);
		$this->assertSame('999993653', $answer['originId']);
		$this->assertSame('2026-09-18T08:00:00+00:00', $answer['lastSeenAt']);
		$this->assertSame('known', $answer['lastSeen']);
		$this->assertSame('BRP personen', $answer['synchronization']['name']);
	}//end testASourceOwnedRecordNamesItsSourceAndIdentifier()

	/**
	 * A hand-made record says nobody else owns it, and carries no source and
	 * no origin identifier.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#scenario-a-hand-made-record-says-nobody-else-owns-it
	 */
	public function testAHandMadeRecordReadsLocal(): void {
		$answer = $this->service([])->forObject('obj-unknown')->toArray();

		$this->assertSame(OwnershipState::MODE_LOCAL, $answer['mode']);
		$this->assertNull($answer['source']);
		$this->assertNull($answer['originId']);
	}//end testAHandMadeRecordReadsLocal()

	/**
	 * Before the first run the last-seen answer is unknown, and no timestamp
	 * is borrowed from the synchronisation's own state.
	 *
	 * @return void
	 */
	public function testBeforeTheFirstRunTheLastSeenIsUnknownNotDerived(): void {
		$service = $this->service(
			[['targetId' => 'obj-1', 'synchronizationId' => 'sync-1', 'originId' => '999993653']],
			[
				[
					'uuid' => 'sync-1',
					'name' => 'BRP personen',
					'sourceId' => 'brp-haalcentraal',
					'sourceConfig' => [],
					'sourceLastSynced' => '2026-01-01T00:00:00+00:00',
				],
			]
		);

		$answer = $service->forObject('obj-1')->toArray();

		$this->assertSame('unknown', $answer['lastSeen']);
		$this->assertNull($answer['lastSeenAt'], 'The synchronisation\'s own lastSync is not the object\'s last-seen.');
	}//end testBeforeTheFirstRunTheLastSeenIsUnknownNotDerived()

	/**
	 * A declared mode of `source with local additions` is read back as such.
	 *
	 * @return void
	 */
	public function testADeclaredModeIsReadBack(): void {
		$service = $this->service(
			[['targetId' => 'obj-1', 'synchronizationId' => 'sync-1', 'originId' => '1']],
			[
				[
					'uuid' => 'sync-1',
					'sourceId' => 'brp-haalcentraal',
					'sourceConfig' => ['ownershipMode' => OwnershipState::MODE_SOURCE_WITH_LOCAL_ADDITIONS],
				],
			]
		);

		$this->assertSame(
			OwnershipState::MODE_SOURCE_WITH_LOCAL_ADDITIONS,
			$service->forObject('obj-1')->getMode()
		);
	}//end testADeclaredModeIsReadBack()

	/**
	 * A mode the engine does not know reads `local` rather than claiming an
	 * ownership integriq cannot substantiate.
	 *
	 * @return void
	 */
	public function testAnUnknownModeReadsLocal(): void {
		$service = $this->service(
			[['targetId' => 'obj-1', 'synchronizationId' => 'sync-1', 'originId' => '1']],
			[['uuid' => 'sync-1', 'sourceId' => 'brp', 'sourceConfig' => ['ownershipMode' => 'theirs']]]
		);

		$this->assertSame(OwnershipState::MODE_LOCAL, $service->forObject('obj-1')->getMode());
	}//end testAnUnknownModeReadsLocal()

	/**
	 * A contract whose synchronisation cannot be found reads `local`, rather
	 * than inferring ownership from the presence of a contract alone.
	 *
	 * @return void
	 */
	public function testAContractAloneDoesNotProveOwnership(): void {
		$service = $this->service(
			[['targetId' => 'obj-1', 'synchronizationId' => 'sync-gone', 'originId' => '1']],
			[]
		);

		$this->assertSame(OwnershipState::MODE_LOCAL, $service->forObject('obj-1')->getMode());
	}//end testAContractAloneDoesNotProveOwnership()

	/**
	 * A row for a different object does not answer this object's question,
	 * even when the read hands back rows the filter should have excluded.
	 *
	 * @return void
	 */
	public function testARowForAnotherObjectIsNotThisObjectsAnswer(): void {
		$service = $this->service(
			[['targetId' => 'obj-2', 'synchronizationId' => 'sync-1', 'originId' => '999993653']],
			[['uuid' => 'sync-1', 'sourceId' => 'brp', 'sourceConfig' => []]]
		);

		$this->assertSame(OwnershipState::MODE_LOCAL, $service->forObject('obj-1')->getMode());
	}//end testARowForAnotherObjectIsNotThisObjectsAnswer()

	/**
	 * The absence state reaches the consuming app in the same answer.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#scenario-dossiq-renders-a-party-as-the-registrys
	 */
	public function testTheAbsenceStateIsPartOfTheSameAnswer(): void {
		$service = $this->service(
			[
				[
					'targetId' => 'obj-1',
					'synchronizationId' => 'sync-1',
					'originId' => '999993653',
					'sourceLastSeen' => '2026-09-17T08:00:00+00:00',
					'absentAtSource' => true,
					'endedAt' => '2026-09-18T08:00:00+00:00',
				],
			],
			[['uuid' => 'sync-1', 'sourceId' => 'brp', 'sourceConfig' => []]]
		);

		$answer = $service->forObject('obj-1')->toArray();

		$this->assertTrue($answer['absentAtSource']);
		$this->assertSame('2026-09-18T08:00:00+00:00', $answer['endedAt']);
	}//end testTheAbsenceStateIsPartOfTheSameAnswer()

	/**
	 * A contract read that fails reads local leniently, and throws in strict mode.
	 *
	 * @return void
	 */
	public function testAFailedContractReadThrowsOnlyInStrictMode(): void {
		$objectService = $this->createMock(OrObjectService::class);
		$objectService->method('findAll')->willThrowException(new RuntimeException('database gone'));
		$service = new RecordOwnershipService($objectService, $this->createMock(LoggerInterface::class));

		$this->assertSame(OwnershipState::MODE_LOCAL, $service->forObject('obj-1')->toArray()['mode']);

		try {
			$service->forObjectOrFail('obj-1');
			$this->fail('a strict read must not answer local after a failed read');
		} catch (OwnershipReadFailed $failure) {
			$this->assertFalse($failure->contractFound);
		}
	}//end testAFailedContractReadThrowsOnlyInStrictMode()

	/**
	 * A failed synchronisation read after the contract was found says so.
	 *
	 * @return void
	 */
	public function testAFailedSynchronisationReadAfterAContractIsMarked(): void {
		$objectService = $this->createMock(OrObjectService::class);
		$objectService->method('findAll')->willReturnCallback(
			function (array $config): array {
				if (($config['filters']['schema'] ?? '') === 'synchronization') {
					throw new RuntimeException('database gone');
				}

				return ['results' => [$this->entity(['targetId' => 'obj-1', 'synchronizationId' => 'sync-1'])]];
			}
		);
		$service = new RecordOwnershipService($objectService, $this->createMock(LoggerInterface::class));

		$this->expectException(OwnershipReadFailed::class);
		try {
			$service->forObjectOrFail('obj-1');
		} catch (OwnershipReadFailed $failure) {
			$this->assertTrue($failure->contractFound);
			throw $failure;
		}
	}//end testAFailedSynchronisationReadAfterAContractIsMarked()
	/**
	 * A synchronisation is found by its OpenRegister id, the id a contract names
	 * it by. OpenRegister keeps no `uuid` written in an object's body, so a
	 * synchronisation made through the API or the UI carries none.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#requirement-the-consuming-app-reads-ownership-through-one-contract-req-sor-006
	 */
	public function testASynchronisationWithoutAUuidPropertyIsFoundByItsId(): void {
		$objectService = $this->createMock(originalClassName: OrObjectService::class);
		$objectService->method('findAll')->willReturnCallback(
			function (array $config): array {
				if (($config['filters']['schema'] ?? '') === 'synchronization') {
					return ['results' => []];
				}

				return ['results' => [$this->entity(row: ['targetId' => 'obj-1', 'synchronizationId' => 'sync-1', 'originId' => 'pw-a'])]];
			}
		);
		$objectService->expects($this->once())->method('find')
			->with('sync-1')
			->willReturn($this->entity(row: ['name' => 'Medewerkers', 'sourceId' => 'directory', 'sourceConfig' => ['ownershipMode' => 'source']]));
		$service = new RecordOwnershipService(objectService: $objectService, logger: $this->createMock(originalClassName: LoggerInterface::class));

		$answer = $service->forObject(targetId: 'obj-1')->toArray();

		$this->assertSame(expected: OwnershipState::MODE_SOURCE, actual: $answer['mode']);
		$this->assertSame(expected: 'directory', actual: $answer['source']);
		$this->assertSame(expected: 'Medewerkers', actual: $answer['synchronization']['name']);
	}//end testASynchronisationWithoutAUuidPropertyIsFoundByItsId()

	/**
	 * A failed read of the synchronisation by id is marked like a failed search.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#requirement-the-consuming-app-reads-ownership-through-one-contract-req-sor-006
	 */
	public function testAFailedSynchronisationReadByIdIsMarkedInStrictMode(): void {
		$objectService = $this->createMock(originalClassName: OrObjectService::class);
		$objectService->method('findAll')->willReturn(
			['results' => [$this->entity(row: ['targetId' => 'obj-1', 'synchronizationId' => 'sync-1'])]]
		);
		$objectService->method('find')->willThrowException(new RuntimeException('database gone'));
		$service = new RecordOwnershipService(objectService: $objectService, logger: $this->createMock(originalClassName: LoggerInterface::class));

		$this->expectException(exception: OwnershipReadFailed::class);
		try {
			$service->forObjectOrFail(targetId: 'obj-1');
		} catch (OwnershipReadFailed $failure) {
			$this->assertTrue(condition: $failure->contractFound);
			throw $failure;
		}
	}//end testAFailedSynchronisationReadByIdIsMarkedInStrictMode()
	/**
	 * A synchronisation missing by id, or whose read by id fails outside strict mode, is still found by its uuid property.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-owned-records/spec.md#requirement-the-consuming-app-reads-ownership-through-one-contract-req-sor-006
	 */
	public function testASynchronisationNotReadableByIdFallsBackToItsUuid(): void {
		foreach ([new \OCP\AppFramework\Db\DoesNotExistException('gone'), new RuntimeException('database gone')] as $failure) {
			$objectService = $this->createMock(originalClassName: OrObjectService::class);
			$objectService->method('findAll')->willReturnCallback(
				function (array $config): array {
					if (($config['filters']['schema'] ?? '') === 'synchronization') {
						return ['results' => [$this->entity(row: ['uuid' => 'sync-1', 'sourceId' => 'brp', 'sourceConfig' => ['ownershipMode' => 'source']])]];
					}

					return ['results' => [$this->entity(row: ['targetId' => 'obj-1', 'synchronizationId' => 'sync-1'])]];
				}
			);
			$objectService->method('find')->willThrowException($failure);
			$service = new RecordOwnershipService(objectService: $objectService, logger: $this->createMock(originalClassName: LoggerInterface::class));

			$answer = $service->forObject(targetId: 'obj-1')->toArray();

			$this->assertSame(expected: OwnershipState::MODE_SOURCE, actual: $answer['mode'], message: get_class($failure));
			$this->assertSame(expected: 'brp', actual: $answer['source'], message: get_class($failure));
		}
	}//end testASynchronisationNotReadableByIdFallsBackToItsUuid()
}//end class
