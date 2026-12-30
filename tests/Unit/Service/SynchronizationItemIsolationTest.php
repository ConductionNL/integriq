<?php

/**
 * Unit tests for per-item isolation + dead-letter capture in
 * SynchronizationService::synchronizeExternToIntern()'s object loop.
 *
 * Named/placed to mirror design.md's suggested
 * `tests/Integration/Service/SynchronizationItemIsolationTest.php`, but
 * placed under tests/Unit/Service/ instead: `phpunit-unit.xml` only wires
 * `tests/Unit` into the executed suite (no `tests/Integration` testsuite
 * exists in this app), so a test placed under the design's suggested path
 * would silently never run in CI/the local baseline. Drives the loop with
 * plain PHPUnit mocks (no real HTTP/DB), same spirit as `Integration`
 * despite the directory name.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-per-item-isolation-and-dead-letter-capture-during-extern-to-intern-sync-req-008
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationRunLog;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\SyncItemDeadLetterService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;

/**
 * TC-11 — one bad sync item does not abort the pass.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-per-item-isolation-and-dead-letter-capture-during-extern-to-intern-sync-req-008
 */
class SynchronizationItemIsolationTest extends TestCase {

	/**
	 * @var ORObjectService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $orObjectService;

	/**
	 * @var CallService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $callService;

	/**
	 * @var SynchronizationLogService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $synchronizationLogService;

	/**
	 * @var SyncItemDeadLetterService|\PHPUnit\Framework\MockObject\MockObject
	 */
	private $syncItemDeadLetterService;

	/**
	 * Build a partial SynchronizationService mock whose `getAllObjectsFromSource()`
	 * is stubbed to return the given object list — every other method runs
	 * for real, exercising the actual per-item try/catch loop under test.
	 *
	 * @param array $objectList The objects `getAllObjectsFromSource()` should return.
	 *
	 * @return SynchronizationService
	 */
	private function buildServiceReturningObjects(array $objectList): SynchronizationService {
		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->orObjectService->method('saveObject')->willReturnCallback(
			function ($object = [], ObjectSaveOptions $options = new ObjectSaveOptions()) {
				$register = $options->target->register;
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$entity = new ObjectEntity();
				$entity->setUuid($uuid ?? 'saved-synchronization');
				$entity->setObject(is_array($object) === true ? $object : []);
				return $entity;
			}
		);
		$this->orObjectService->method('findAll')->willReturn(['results' => [], 'total' => 0]);

		$this->callService = $this->createMock(CallService::class);
		$this->callService->method('applyConfigDot')->willReturnArgument(0);

		$this->synchronizationLogService = $this->createMock(SynchronizationLogService::class);
		$this->synchronizationLogService->method('createFromArray')->willReturnCallback(
			static fn (array $object) => (new SynchronizationRunLog())->hydrate($object)
		);
		$this->synchronizationLogService->method('update')->willReturnCallback(
			static fn (SynchronizationRunLog $log) => $log
		);

		$this->syncItemDeadLetterService = $this->createMock(SyncItemDeadLetterService::class);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			function (string $id) {
				if ($id === SyncItemDeadLetterService::class) {
					return $this->syncItemDeadLetterService;
				}

				return null;
			}
		);

		$objectService = $this->createMock(ObjectService::class);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		$service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs(
				[
					$this->callService,
					$this->createMock(MappingService::class),
					$container,
					$this->orObjectService,
					$objectService,
					$this->createMock(LoggerInterface::class),
					$this->synchronizationLogService,
					$appConfig,
					$this->createMock(\OCA\Integriq\Service\SynchronizationApprovalGate::class),
				]
			)
			->onlyMethods(['getAllObjectsFromSource'])
			->getMock();

		$service->method('getAllObjectsFromSource')->willReturn($objectList);

		return $service;
	}//end buildServiceReturningObjects()

	/**
	 * TC-11 — a synchronization fetching 3 objects where the middle object
	 * has no resolvable origin id (a naturally-thrown Exception deep inside
	 * `processSynchronizationObject()`) does not abort the pass: the other
	 * two objects are still visited (skipped via the configured JsonLogic
	 * condition — kept deliberately simple so the "surviving" path does not
	 * need to mock the full create/update contract machinery), the failing
	 * object is dead-lettered via SyncItemDeadLetterService, and the
	 * synchronization_log is still persisted at the end.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-per-item-isolation-and-dead-letter-capture-during-extern-to-intern-sync-req-008
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-one-bad-item-does-not-abort-the-sync-pass
	 */
	public function testOneBadItemDoesNotAbortTheSyncPass(): void {
		$objectList = [
			['process' => false, 'id' => 'obj-1'],
			// No 'id' key — getOriginId() throws a real Exception for this one.
			['process' => true],
			['process' => false, 'id' => 'obj-3'],
		];

		$service = $this->buildServiceReturningObjects($objectList);

		$this->syncItemDeadLetterService->expects($this->once())
			->method('recordFailure')
			->with(
				$this->anything(),
				$this->callback(static fn ($payload) => $payload === ['process' => true]),
				$this->stringContains('Could not find origin id'),
				$this->isNull()
			);

		$synchronization = [
			'uuid' => 'sync-1',
			'id' => 'sync-1',
			'name' => 'isolation-test',
			'sourceId' => 'source-1',
			'conditions' => ['==' => [['var' => 'process'], true]],
		];

		$result = $service->synchronize(synchronization: $synchronization);

		$this->assertIsArray($result);
		$this->assertSame(1, $result['result']['objects']['invalid']);
		$this->assertSame(2, $result['result']['objects']['skipped']);
		$this->assertSame(3, $result['result']['objects']['found']);
	}//end testOneBadItemDoesNotAbortTheSyncPass()

	/**
	 * Conditions in the shape the synchronization schema and editor store, a
	 * list of JsonLogic groups, filter a pull like a bare JsonLogic object does.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
	 */
	public function testListShapedConditionsSkipAPulledObjectThatDoesNotMatch(): void {
		$service = $this->buildServiceReturningObjects(
			[
				['process' => false, 'id' => 'obj-1'],
				['process' => false, 'id' => 'obj-2'],
			]
		);

		$result = $service->synchronize(
			synchronization: [
				'uuid' => 'sync-1',
				'id' => 'sync-1',
				'name' => 'list-shaped-conditions',
				'sourceId' => 'source-1',
				'conditions' => [['==' => [['var' => 'process'], true]]],
			]
		);

		$this->assertSame(2, $result['result']['objects']['found']);
		$this->assertSame(2, $result['result']['objects']['skipped']);
		$this->assertSame(0, $result['result']['objects']['invalid']);
	}//end testListShapedConditionsSkipAPulledObjectThatDoesNotMatch()

	/**
	 * A push from a register/schema source does not run for an object its
	 * list-shaped conditions reject: a staged document is not delivered.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-synchronization-orchestration-and-direction-routing-req-001
	 */
	public function testListShapedConditionsStopAPushForAnObjectThatDoesNotMatch(): void {
		$service = $this->buildServiceReturningObjects([]);

		$group  = ['==' => [['var' => 'processingStatus'], 'ready_for_writeback']];
		$shapes = ['list' => [$group], 'object' => $group];
		foreach ($shapes as $shape => $conditions) {
			$object   = ['id' => 'doc-1', 'processingStatus' => 'staged'];
			$contract = $service->synchronize(
				synchronization: [
					'uuid' => 'push-1',
					'id' => 'push-1',
					'name' => 'list-shaped-push',
					'sourceType' => 'register/schema',
					'sourceId' => 'filinq/externalDocument',
					'targetType' => 'api',
					'targetId' => 'documenten',
					'conditions' => $conditions,
				],
				force: true,
				object: $object
			);

			$this->assertNull($contract, $shape);
		}
	}//end testListShapedConditionsStopAPushForAnObjectThatDoesNotMatch()
}//end class
