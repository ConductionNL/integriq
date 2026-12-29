<?php

/**
 * SynchronizationService: what an OpenRegister object event sets in motion.
 *
 * `handleObjectEventSynchronization()` runs inside the host save that fired the
 * event, so it routes the object to the synchronizations that read from its
 * register/schema and to those triggered by it as a related object, records a
 * refused write-back on the object, and never lets a failure escape into the
 * host save. `synchronizeToTarget()` is the single-object push beside it.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/synchronization-engine/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use Exception;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\ContractIdentity;
use OCA\Integriq\Service\Helper\FlowToken;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\TargetWriteRefusedException;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Object-event routing and the single-object push.
 */
#[CoversClass(SynchronizationService::class)]
#[UsesClass(TargetWriteRefusedException::class)]
#[UsesClass(FlowToken::class)]
#[UsesClass(RegisterSave::class)]
#[UsesClass(ContractIdentity::class)]
class SynchronizationServiceObjectEventTest extends TestCase {

	/**
	 * The OpenRegister object service double.
	 *
	 * @var OrObjectService&MockObject
	 */
	private $orObjectService;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private $logger;

	/**
	 * Synchronizations reading the object's register/schema directly.
	 *
	 * @var array<int, array>
	 */
	private array $direct = [];

	/**
	 * Synchronizations of source type register/schema (related-object candidates).
	 *
	 * @var array<int, array>
	 */
	private array $registerSchemaSyncs = [];

	/**
	 * Contracts the register holds.
	 *
	 * @var array<int, array>
	 */
	private array $contracts = [];

	/**
	 * The service under test, with its run entry points replaced.
	 *
	 * @var SynchronizationService&MockObject
	 */
	private $service;

	/**
	 * Build the service over doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = $this->createMock(OrObjectService::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$callService = $this->createMock(CallService::class);
		$callService->method('applyConfigDot')->willReturnArgument(0);

		$this->orObjectService->method('findAll')->willReturnCallback(
			function (array $config = []) {
				$filters = $config['filters'];
				if ($filters['schema'] === 'synchronization_contract') {
					return ['results' => array_map(fn (array $c) => $this->entity(payload: $c), $this->contracts)];
				}

				if (isset($filters['sourceType']) === false) {
					return ['results' => array_map(fn (array $s) => $this->entity(payload: $s), $this->direct)];
				}

				return array_map(fn (array $s) => $this->entity(payload: $s), $this->registerSchemaSyncs);
			}
		);

		$this->service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs(
				[
					$callService,
					$this->createMock(MappingService::class),
					$this->createMock(ContainerInterface::class),
					$this->orObjectService,
					$this->createMock(ObjectService::class),
					$this->logger,
					$this->createMock(SynchronizationLogService::class),
					$this->createMock(IAppConfig::class),
					$this->createMock(SynchronizationApprovalGate::class),
				]
			)
			->onlyMethods(['synchronize', 'synchronizeContract', 'resolveParentObjectForRelatedObjectTrigger'])
			->getMock();

	}//end setUp()

	/**
	 * An OpenRegister entity double serialising to the given payload.
	 *
	 * @param array $payload The payload.
	 *
	 * @return ObjectEntity&MockObject
	 */
	private function entity(array $payload): ObjectEntity {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('jsonSerialize')->willReturn($payload);

		return $entity;

	}//end entity()

	/**
	 * The object an event is about: a real stub entity in register 5, schema 7.
	 *
	 * @param array $body The object body.
	 *
	 * @return ObjectEntity
	 */
	private function eventObject(array $body = ['title' => 'Zaak']): ObjectEntity {
		$object = new ObjectEntity();
		$object->setUuid('obj-uuid');
		$object->setObject($body);
		$object->setRegister('5');
		$object->setSchema('7');

		return $object;

	}//end eventObject()

	/**
	 * An unknown mutation type, or an object outside any register/schema, triggers nothing.
	 *
	 * @return void
	 */
	public function testAnUnknownMutationOrAnUnplacedObjectTriggersNothing(): void {
		$this->orObjectService->expects($this->never())->method('findAll');
		$this->service->expects($this->never())->method('synchronize');

		$this->service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'publish');

		$unplaced = new ObjectEntity();
		$unplaced->setUuid('x');
		$this->service->handleObjectEventSynchronization(object: $unplaced, eventMutationType: 'create');

	}//end testAnUnknownMutationOrAnUnplacedObjectTriggersNothing()

	/**
	 * A created object is pushed through every direct synchronization that
	 * listens for creates; one limited to updates is skipped. A push that the
	 * target accepted clears a recorded conflict on the object, silently.
	 *
	 * @return void
	 */
	public function testACreatePushesThroughListeningSynchronizationsAndClearsAConflict(): void {
		$this->direct = [
			['id' => 'updates-only', 'sourceConfig' => ['triggerOnlyOnEvents' => ' update ']],
			['id' => 'push', 'sourceConfig' => ['triggerOnlyOnEvents' => ['create', 'UPDATE']], 'targetConfig' => ['conflictStatusProperty' => 'syncState']],
		];

		$pushed = [];
		$this->service->expects($this->once())->method('synchronize')->willReturnCallback(
			function ($synchronization, $isTest, $force, &$object = null, $mutationType = null) use (&$pushed) {
				$pushed[] = [$synchronization['id'], $force, $object, $mutationType];
				return [];
			}
		);

		$marked = null;
		$this->orObjectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function ($data, $options) use (&$marked) {
				$marked = [$data, $options->uuid, $options->policy->silent, $options->target->register, $options->target->schema];
				return new ObjectEntity();
			}
		);

		$this->service->handleObjectEventSynchronization(
			object: $this->eventObject(body: ['title' => 'Zaak', 'syncState' => 'conflict']),
			eventMutationType: 'create'
		);

		$this->assertSame([['push', true, ['uuid' => 'obj-uuid', 'title' => 'Zaak', 'syncState' => 'conflict'], null]], $pushed);
		$this->assertSame([['title' => 'Zaak', 'syncState' => 'synced'], 'obj-uuid', true, '5', '7'], $marked);

	}//end testACreatePushesThroughListeningSynchronizationsAndClearsAConflict()

	/**
	 * A delete runs the synchronization as a forced delete of the entity itself;
	 * an object without a recorded conflict is left untouched.
	 *
	 * @return void
	 */
	public function testADeleteRunsAForcedDeleteWithTheEntity(): void {
		$this->direct = [['id' => 'push', 'sourceConfig' => ['triggerOnlyOnEvents' => 7]]];
		$object = $this->eventObject();

		$this->service->expects($this->once())->method('synchronize')->willReturnCallback(
			function ($synchronization, $isTest, $force, &$eventObject = null, $mutationType = null) use ($object) {
				$this->assertSame('push', $synchronization['id']);
				$this->assertTrue($force);
				$this->assertSame($object, $eventObject);
				$this->assertSame('delete', $mutationType);
				return [];
			}
		);
		$this->orObjectService->expects($this->never())->method('saveObject');

		$this->service->handleObjectEventSynchronization(object: $object, eventMutationType: 'delete');

	}//end testADeleteRunsAForcedDeleteWithTheEntity()

	/**
	 * A target that refuses the push marks the object as in conflict; a failing
	 * conflict write is logged, not thrown.
	 *
	 * @return void
	 */
	public function testARefusedPushMarksTheObjectInConflict(): void {
		$this->direct = [['id' => 'push']];

		$this->service->method('synchronize')->willThrowException(
			new TargetWriteRefusedException(statusCode: 409, statusProperty: 'syncState')
		);
		$this->orObjectService->expects($this->once())->method('saveObject')
			->with(['title' => 'Zaak', 'syncState' => 'conflict'])
			->willThrowException(new RuntimeException('no such property'));

		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(
			function (string $message, array $context = []) use (&$warnings) {
				$warnings[] = [$message, $context];
			}
		);

		$this->service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'update');

		$this->assertCount(2, $warnings);
		$this->assertStringStartsWith('Write-back refused for synchronization push:', $warnings[0][0]);
		$this->assertSame(['statusCode' => 409, 'objectId' => 'obj-uuid'], $warnings[0][1]);
		$this->assertStringContainsString('Could not record syncState = conflict on object obj-uuid (schema 7)', $warnings[1][0]);

	}//end testARefusedPushMarksTheObjectInConflict()

	/**
	 * A failing direct synchronization is logged and does not stop the related-object
	 * triggers: those run against the resolved parent, skip what was already
	 * processed or does not resolve, and log their own failures.
	 *
	 * @return void
	 */
	public function testRelatedObjectTriggersRunAgainstTheResolvedParent(): void {
		$this->direct = [['id' => 'direct-ok'], ['id' => 'direct-broken']];
		$trigger = ['triggerFromRelatedObjects' => ['5/7' => ['zaak' => ['update']]]];
		$this->registerSchemaSyncs = [
			['id' => 'direct-ok', 'sourceConfig' => $trigger],
			['id' => 'no-trigger', 'sourceConfig' => []],
			['id' => 'other-source', 'sourceConfig' => ['triggerFromRelatedObjects' => ['1/1' => ['zaak' => ['update']]]]],
			['id' => 'deletes-only', 'sourceConfig' => ['triggerFromRelatedObjects' => ['5/7' => ['zaak' => ['delete']]]]],
			['id' => 'filtered', 'sourceConfig' => $trigger + ['triggerOnlyOnEvents' => 'create']],
			['id' => 'unresolved', 'sourceConfig' => $trigger],
			['id' => 'parent', 'sourceConfig' => $trigger],
			['id' => 'parent-broken', 'sourceConfig' => $trigger],
		];

		$this->service->method('resolveParentObjectForRelatedObjectTrigger')->willReturnCallback(
			function (array $synchronization, array $triggerObject, $register, $schema, $mutationType) {
				$this->assertSame(['5', '7', 'update'], [$register, $schema, $mutationType]);
				return match ($synchronization['id']) {
					'unresolved' => null,
					default => ['parentOf' => $triggerObject['uuid']],
				};
			}
		);

		$ran = [];
		$this->service->method('synchronize')->willReturnCallback(
			function ($synchronization, $isTest, $force, &$object = null) use (&$ran) {
				$ran[] = [$synchronization['id'], $object];
				if (str_ends_with($synchronization['id'], 'broken') === true) {
					throw new Exception('boom');
				}

				return [];
			}
		);

		$errors = [];
		$this->logger->method('error')->willReturnCallback(
			function (string $message) use (&$errors) {
				$errors[] = $message;
			}
		);

		$this->service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'update');

		$this->assertSame(
			['direct-ok', 'direct-broken', 'parent', 'parent-broken'],
			array_column($ran, 0)
		);
		$this->assertSame(['parentOf' => 'obj-uuid'], $ran[2][1]);
		$this->assertSame(
			[
				'Failed to process object event: boom for synchronization direct-broken',
				'Failed to process related-object trigger: boom for synchronization parent-broken',
			],
			$errors
		);

	}//end testRelatedObjectTriggersRunAgainstTheResolvedParent()

	/**
	 * Nothing escapes into the host save: a missing synchronization store reads as
	 * "nothing to run", and any other failure is logged.
	 *
	 * @return void
	 */
	public function testNoFailureEscapesIntoTheHostSave(): void {
		$orObjectService = $this->createMock(OrObjectService::class);
		$orObjectService->expects($this->exactly(3))->method('findAll')->willReturnOnConsecutiveCalls(
			$this->throwException(new DoesNotExistException('register integriq not found')),
			$this->throwException(new DoesNotExistException('register integriq not found')),
			$this->throwException(new RuntimeException('database gone'))
		);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->exactly(2))->method('debug')
			->with($this->stringContains('integriq synchronization store not found'));
		$logger->expects($this->once())->method('error')
			->with('Failed to handle object event synchronization: database gone', $this->arrayHasKey('exception'));

		// A fresh service per event: lookups are cached per service instance.
		$build = fn (): SynchronizationService => new SynchronizationService(
			$this->createMock(CallService::class),
			$this->createMock(MappingService::class),
			$this->createMock(ContainerInterface::class),
			$orObjectService,
			$this->createMock(ObjectService::class),
			$logger,
			$this->createMock(SynchronizationLogService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class)
		);

		$build()->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'create');
		$build()->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'create');

	}//end testNoFailureEscapesIntoTheHostSave()

	/**
	 * Repeated events for one register/schema read the synchronizations once.
	 *
	 * @return void
	 */
	public function testRepeatedEventsReadTheSynchronizationsOnce(): void {
		$calls = 0;
		$orObjectService = $this->createMock(OrObjectService::class);
		$orObjectService->method('findAll')->willReturnCallback(
			function () use (&$calls) {
				$calls++;
				return ['results' => []];
			}
		);
		$service = new SynchronizationService(
			$this->createMock(CallService::class),
			$this->createMock(MappingService::class),
			$this->createMock(ContainerInterface::class),
			$orObjectService,
			$this->createMock(ObjectService::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(SynchronizationLogService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class)
		);

		$service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'create');
		$afterFirst = $calls;
		$service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'update');
		$service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'delete');

		$this->assertSame(2, $afterFirst);
		$this->assertSame(2, $calls);

	}//end testRepeatedEventsReadTheSynchronizationsOnce()

	/**
	 * A related-object trigger on another register/schema does not reach the event: nothing runs and no parent is resolved.
	 *
	 * @return void
	 */
	public function testATriggerOnAnotherSourceDoesNotReachTheEvent(): void {
		$this->direct = [];
		$this->registerSchemaSyncs = [
			['id' => 'other-source', 'sourceConfig' => ['triggerFromRelatedObjects' => ['1/1' => ['zaak' => ['update']]]]],
			['id' => 'no-trigger', 'sourceConfig' => []],
		];
		$this->service->expects($this->never())->method('resolveParentObjectForRelatedObjectTrigger');
		$this->service->expects($this->never())->method('synchronize');

		$this->service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'update');

	}//end testATriggerOnAnotherSourceDoesNotReachTheEvent()

	/**
	 * Events that no trigger names hydrate the register/schema synchronizations once, not once per event.
	 *
	 * @return void
	 */
	public function testUnreachedEventsHydrateTheSynchronizationsOnce(): void {
		$hydrated = 0;
		$synchronization = $this->createMock(ObjectEntity::class);
		$synchronization->method('jsonSerialize')->willReturnCallback(
			function () use (&$hydrated) {
				$hydrated++;
				return ['id' => 'other-source', 'sourceConfig' => ['triggerFromRelatedObjects' => ['1/1' => ['zaak' => ['update']]]]];
			}
		);
		$orObjectService = $this->createMock(OrObjectService::class);
		$orObjectService->method('findAll')->willReturnCallback(
			fn (array $config) => ['results' => isset($config['filters']['sourceType']) === true ? [$synchronization] : []]
		);
		$service = new SynchronizationService(
			$this->createMock(CallService::class),
			$this->createMock(MappingService::class),
			$this->createMock(ContainerInterface::class),
			$orObjectService,
			$this->createMock(ObjectService::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(SynchronizationLogService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class)
		);

		$service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'create');
		$service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'update');
		$service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'update');

		$this->assertSame(1, $hydrated);

	}//end testUnreachedEventsHydrateTheSynchronizationsOnce()

	/**
	 * Without a synchronization for the object's register/schema there is nothing to push.
	 *
	 * @return void
	 */
	public function testSynchronizeToTargetWithoutASynchronizationReturnsNothing(): void {
		$this->service->expects($this->never())->method('synchronizeContract');
		$this->orObjectService->expects($this->never())->method('saveObject');

		$this->assertSame([], $this->service->synchronizeToTarget(object: $this->eventObject()));

	}//end testSynchronizeToTargetWithoutASynchronizationReturnsNothing()

	/**
	 * With no contract for the object yet, one is created for the first matching
	 * synchronization, the object is pushed under it, and the resulting contract persisted.
	 *
	 * @return void
	 */
	public function testSynchronizeToTargetCreatesAContractPushesAndPersists(): void {
		$this->registerSchemaSyncs = [['id' => 'sync-1'], ['id' => 'sync-2']];

		$saves = [];
		$this->orObjectService->expects($this->exactly(2))->method('saveObject')->willReturnCallback(
			function ($object, $options) use (&$saves) {
				$saves[] = [$object, $options->target->schema, $options->uuid];
				return $this->entity(payload: $object + ['id' => $options->uuid]);
			}
		);

		$this->service->expects($this->once())->method('synchronizeContract')->willReturnCallback(
			function (array $contract, FlowToken &$flowToken, ?array $synchronization, array &$object, $isTest, $force) {
				$this->assertSame('sync-1', $synchronization['id']);
				$this->assertSame('sync-1', $contract['synchronizationId']);
				$this->assertSame('obj-uuid', $contract['originId']);
				$this->assertSame(['uuid' => 'obj-uuid', 'title' => 'Zaak'], $object);
				$this->assertTrue($force);
				$this->assertFalse($isTest);
				return ['contract' => ['uuid' => 'c-1', 'id' => 12, 'targetId' => 'remote-9']];
			}
		);

		$result = $this->service->synchronizeToTarget(object: $this->eventObject(), force: true);

		// The new contract got a minted uuid and the starting version; the legacy int id is dropped on persist.
		$this->assertSame('sync-1', $saves[0][0]['synchronizationId']);
		$this->assertSame('0.0.1', $saves[0][0]['version']);
		$this->assertSame($saves[0][0]['uuid'], $saves[0][2]);
		$this->assertSame('synchronization_contract', $saves[0][1]);
		$this->assertSame([['uuid' => 'c-1', 'targetId' => 'remote-9'], 'synchronization_contract', 'c-1'], $saves[1]);
		$this->assertSame([['uuid' => 'c-1', 'targetId' => 'remote-9', 'id' => 'c-1']], $result);

	}//end testSynchronizeToTargetCreatesAContractPushesAndPersists()

	/**
	 * An existing contract is reused, and a push that failed returns nothing.
	 *
	 * @return void
	 */
	public function testSynchronizeToTargetReusesTheContractAndReturnsNothingOnFailure(): void {
		$this->registerSchemaSyncs = [['id' => 'sync-1']];
		$this->contracts = [['id' => 'c-7', 'originId' => 'obj-uuid']];
		$this->orObjectService->expects($this->never())->method('saveObject');

		$this->service->expects($this->once())->method('synchronizeContract')->willReturnCallback(
			function (array $contract) {
				$this->assertSame(['id' => 'c-7', 'originId' => 'obj-uuid'], $contract);
				return new Exception('target down');
			}
		);

		$this->assertSame([], $this->service->synchronizeToTarget(object: $this->eventObject()));

	}//end testSynchronizeToTargetReusesTheContractAndReturnsNothingOnFailure()

}//end class
