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
	 * The container double, which gives the OpenRegister mappers.
	 *
	 * @var ContainerInterface&MockObject
	 */
	private $container;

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
	 * The filters of every stored-row synchronization search, in order.
	 *
	 * @var array<int, array>
	 */
	private array $slugSearches = [];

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
		SynchronizationService::forgetEventLookups();

		$this->container = $this->createMock(ContainerInterface::class);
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

		$this->orObjectService->method('searchObjectsBySlug')->willReturnCallback(
			function ($target, array $filters = []) {
				$this->slugSearches[] = $filters;
				$rows = $this->registerSchemaSyncs;
				if (isset($filters['sourceType']) === false) {
					$rows = $this->direct;
				}

				return array_map(fn (array $s) => $this->entity(payload: $s), $rows);
			}
		);

		$this->service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs(
				[
					$callService,
					$this->createMock(MappingService::class),
					$this->container,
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
	 * Drop the kept lookups, so no other test sees them.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		SynchronizationService::forgetEventLookups();
		parent::tearDown();

	}//end tearDown()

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
		$entity->method('getObject')->willReturn($payload);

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
	 * Scenario: a synchronization whose source names slugs runs on an object write.
	 *
	 * The event object carries register 5 and schema 7; the synchronization names them `integriq/eol_cycle`.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md
	 *
	 * @return void
	 */
	public function testASynchronizationNamingSlugsRunsOnAnObjectWrite(): void {
		$this->slugMappers(registerSlug: 'integriq', schemaSlug: 'eol_cycle');
		$this->direct = [['id' => 'by-slug']];
		$ran = [];
		$this->service->method('synchronize')->willReturnCallback(
			function ($synchronization) use (&$ran) {
				$ran[] = $synchronization['id'];
				return [];
			}
		);

		$this->service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'create');

		$sourceIds = array_values(array_filter(array_column($this->slugSearches, 'sourceId')));
		$this->assertContains('5/7', $sourceIds);
		$this->assertContains('integriq/eol_cycle', $sourceIds);
		$this->assertSame(['by-slug', 'by-slug'], array_slice($ran, 0, 2));
	}//end testASynchronizationNamingSlugsRunsOnAnObjectWrite()

	/**
	 * Scenario: related-object triggers named by slug fire.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md
	 *
	 * @return void
	 */
	public function testARelatedObjectTriggerNamedBySlugFires(): void {
		$this->slugMappers(registerSlug: 'integriq', schemaSlug: 'eol_cycle');
		$this->registerSchemaSyncs = [
			['id' => 'by-slug', 'sourceConfig' => ['triggerFromRelatedObjects' => ['integriq/eol_cycle' => ['zaak' => ['update']]]]],
			['id' => 'other', 'sourceConfig' => ['triggerFromRelatedObjects' => ['integriq/other' => ['zaak' => ['update']]]]],
		];
		$this->service->method('resolveParentObjectForRelatedObjectTrigger')->willReturn(['parent' => true]);
		$ran = [];
		$this->service->method('synchronize')->willReturnCallback(
			function ($synchronization) use (&$ran) {
				$ran[] = $synchronization['id'];
				return [];
			}
		);

		$this->service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'update');

		$this->assertSame(['by-slug'], $ran);
	}//end testARelatedObjectTriggerNamedBySlugFires()

	/**
	 * Make the container answer the OpenRegister mappers for register 5 and schema 7.
	 *
	 * @param string $registerSlug The register's slug.
	 * @param string $schemaSlug The schema's slug.
	 *
	 * @return void
	 */
	private function slugMappers(string $registerSlug, string $schemaSlug): void {
		$mapper = static fn (string $slug): object => new class($slug) {
			/**
			 * Remember the slug.
			 *
			 * @param string $slug The slug.
			 */
			public function __construct(private string $slug) {
			}

			/**
			 * The entity found by id.
			 *
			 * @param mixed $id The id.
			 *
			 * @return object
			 */
			public function find(mixed $id): object {
				return $this;
			}

			/**
			 * The slug.
			 *
			 * @return string
			 */
			public function getSlug(): string {
				return $this->slug;
			}
		};
		$this->container->method('get')->willReturnCallback(
			static fn (string $id): object => match ($id) {
				'OCA\\OpenRegister\\Db\\RegisterMapper' => $mapper($registerSlug),
				'OCA\\OpenRegister\\Db\\SchemaMapper' => $mapper($schemaSlug),
				default => new \stdClass(),
			}
		);
	}//end slugMappers()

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
	 * The events of one request read each synchronization lookup once, as stored rows,
	 * and never through the rendered findAll.
	 *
	 * @return void
	 */
	public function testOneRequestReadsEachSynchronizationLookupOnce(): void {
		$this->direct = [['id' => 'push']];
		$this->orObjectService->expects($this->never())->method('findAll');
		$this->service->expects($this->exactly(3))->method('synchronize')->willReturn([]);

		$this->service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'create');
		$this->service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'update');

		$this->assertSame(expected: [['sourceId' => '5/7'], ['sourceType' => 'register/schema']], actual: $this->slugSearches);

		// A later event of the same request reads nothing again.
		$this->service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'update');
		$this->assertCount(expectedCount: 2, haystack: $this->slugSearches);

	}//end testOneRequestReadsEachSynchronizationLookupOnce()

	/**
	 * Writing an object that may be a synchronization empties the kept lookups, so
	 * the event after it reads them again and sees the new synchronization.
	 *
	 * @return void
	 */
	public function testWritingASynchronizationReadsTheLookupsAgain(): void {
		$ran = [];
		$this->service->method('synchronize')->willReturnCallback(
			function ($synchronization) use (&$ran) {
				$ran[] = $synchronization['id'];
				return [];
			}
		);
		$this->service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'create');

		$this->direct = [['id' => 'new-push']];
		$this->service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'update');
		$this->assertCount(expectedCount: 2, haystack: $this->slugSearches, message: 'a plain object keeps the lookups');

		$this->service->handleObjectEventSynchronization(
			object: $this->eventObject(body: ['sourceId' => '5/7', 'sourceType' => 'register/schema']),
			eventMutationType: 'update'
		);
		$this->assertCount(expectedCount: 4, haystack: $this->slugSearches, message: 'a synchronization-shaped object reads them again');
		$this->assertSame(expected: ['new-push'], actual: $ran);

	}//end testWritingASynchronizationReadsTheLookupsAgain()

	/**
	 * Nothing escapes into the host save: a missing synchronization store reads as
	 * "nothing to run", and any other failure is logged.
	 *
	 * @return void
	 */
	public function testNoFailureEscapesIntoTheHostSave(): void {
		$orObjectService = $this->createMock(OrObjectService::class);
		$orObjectService->method('searchObjectsBySlug')->willThrowException(new DoesNotExistException('register integriq not found'));
		$orObjectService->expects($this->exactly(3))->method('findAll')->willReturnOnConsecutiveCalls(
			$this->throwException(new DoesNotExistException('register integriq not found')),
			$this->throwException(new DoesNotExistException('register integriq not found')),
			$this->throwException(new RuntimeException('database gone'))
		);
		$debug = [];
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('debug')->willReturnCallback(
			function (string $message) use (&$debug) {
				$debug[] = $message;
			}
		);
		$logger->expects($this->once())->method('error')
			->with('Failed to handle object event synchronization: database gone', $this->arrayHasKey('exception'));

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

		// A missing store reads as nothing to run, and the second event of the request reads nothing again.
		$service = $build();
		$service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'create');
		$service->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'update');

		// Any other failure, in the next request, is logged.
		SynchronizationService::forgetEventLookups();
		$build()->handleObjectEventSynchronization(object: $this->eventObject(), eventMutationType: 'create');

		$storeMissing = array_filter($debug, fn (string $m): bool => str_contains($m, 'integriq synchronization store not found'));
		$this->assertCount(expectedCount: 2, haystack: $storeMissing);

	}//end testNoFailureEscapesIntoTheHostSave()

	/**
	 * An event no synchronization reads from or listens to stops after the two stored lookups, hydrates
	 * nothing, and repeated events for that register/schema read the lookups once.
	 *
	 * @return void
	 */
	public function testRepeatedEventsReadTheSynchronizationsOnce(): void {
		$calls = 0;
		$orObjectService = $this->createMock(OrObjectService::class);
		$orObjectService->method('searchObjectsBySlug')->willReturnCallback(
			callback: function () use (&$calls) {
				$calls++;
				return [];
			}
		);
		$orObjectService->expects($this->never())->method('findAll');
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

		$this->assertSame(expected: 2, actual: $afterFirst);
		$this->assertSame(expected: 2, actual: $calls);

	}//end testRepeatedEventsReadTheSynchronizationsOnce()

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
