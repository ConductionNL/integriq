<?php

/**
 * Unit tests for Run on a register/schema synchronization: every object of the
 * register/schema goes through the push path under one run log, a non-ready
 * object is skipped and never withdrawn, a failing one is counted.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-run-on-a-registerschema-synchronization-pushes-the-ready-objects-req-rsr-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Helper\FlowToken;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationRunLog;
use OCA\Integriq\Service\SynchronizationService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * Run on a register/schema synchronization.
 */
#[CoversClass(SynchronizationService::class)]
#[UsesClass(FlowToken::class)]
#[UsesClass(SynchronizationRunLog::class)]
class SynchronizationRegisterRunTest extends TestCase {

	/**
	 * The contracts the store holds.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $contracts = [];

	/**
	 * The objects in the register/schema, in read order.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $objects = [];

	/**
	 * The findAll configs asked for.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $reads = [];

	/**
	 * The synchronizeContract calls: [contract, object, isTest, mutationType].
	 *
	 * @var array<int,array<int,mixed>>
	 */
	private array $calls = [];

	/**
	 * The run logs persisted.
	 *
	 * @var SynchronizationRunLog[]
	 */
	private array $persisted = [];

	/**
	 * The service, with OpenRegister reads and synchronizeContract recorded.
	 *
	 * @return SynchronizationService The service.
	 */
	private function service(): SynchronizationService {
		$contracts = $this->createMock(SynchronizationContractService::class);
		$contracts->method('findAllObjects')->willReturnCallback(
			function (array $filters = []): array {
				$found = array_filter($this->contracts, static fn (array $contract): bool => $contract['originId'] === ($filters['originId'] ?? null));

				return array_values(
					array_map(
						static function (array $data): ObjectEntity {
							$entity = new ObjectEntity();
							$entity->setUuid($data['uuid']);
							$entity->setObject($data);

							return $entity;
						},
						$found
					)
				);
			}
		);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(static fn (string $id) => ($id === SynchronizationContractService::class ? $contracts : null));

		$openRegister = $this->createMock(ORObjectService::class);
		$openRegister->method('findAll')->willReturnCallback(
			function (array $config = []): array {
				$this->reads[] = $config;

				return ['results' => array_slice($this->objects, ($config['offset'] ?? 0), ($config['limit'] ?? null))];
			}
		);

		$logs = $this->createMock(SynchronizationLogService::class);
		$logs->method('createFromArray')->willReturnCallback(static fn (array $object): SynchronizationRunLog => (new SynchronizationRunLog())->hydrate($object));
		$logs->method('persist')->willReturnCallback(
			function (SynchronizationRunLog $log): SynchronizationRunLog {
				$this->persisted[] = $log;

				return $log;
			}
		);

		$calls = $this->createMock(CallService::class);
		$calls->method('applyConfigDot')->willReturnArgument(0);
		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		$service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs(
				[
					$calls,
					$this->createMock(MappingService::class),
					$container,
					$openRegister,
					$this->createMock(ObjectService::class),
					$this->createMock(LoggerInterface::class),
					$logs,
					$appConfig,
					$this->createMock(SynchronizationApprovalGate::class),
				]
			)
			->onlyMethods(['synchronizeContract'])
			->getMock();
		$service->method('synchronizeContract')->willReturnCallback(
			function (array $contract, FlowToken &$flowToken, ?array $synchronization = null, array &$object = [], ?bool $isTest = false, ?bool $force = false, ?SynchronizationRunLog $log = null, ?string $mutationType = null, $trace = null): array {
				if (($object['explode'] ?? false) === true) {
					throw new RuntimeException('target down');
				}

				$this->calls[] = [$contract, $object, $isTest, $mutationType];

				return ['contract' => array_merge($contract, ['targetId' => 'zgw-' . $object['id']])];
			}
		);

		return $service;
	}//end service()

	/**
	 * Run the delivery synchronization in full.
	 *
	 * @param bool $isTest Whether this is a test run.
	 *
	 * @return array<string,mixed> The serialized run log.
	 */
	private function runInFull(bool $isTest=false, ?array $data=null): array {
		$synchronization = [
			'id' => 'sync-delivery',
			'sourceType' => 'register/schema',
			'sourceId' => '12/34',
			'sourceConfig' => [],
			'targetType' => 'api',
			'targetConfig' => ['deleteWhenConditionsFail' => true],
			'conditions' => ['==' => [['var' => 'deliveryStatus'], 'ready_for_writeback']],
		];

		return $this->service()->synchronize(synchronization: $synchronization, isTest: $isTest, data: $data);
	}//end runInFull()

	/**
	 * A ready object is pushed; a delivered one is skipped and NOT withdrawn, though the flag is set.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-an-object-saved-before-the-synchronization-existed-goes-out-on-run
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-a-delivered-object-is-left-alone
	 */
	public function testReadyObjectsArePushedAndDeliveredOnesAreLeftAlone(): void {
		$this->objects   = [
			['id' => 'd-1', 'deliveryStatus' => 'ready_for_writeback'],
			['id' => 'd-2', 'deliveryStatus' => 'written_back'],
		];
		$this->contracts = [['uuid' => 'c-2', 'synchronizationId' => 'sync-delivery', 'originId' => 'd-2', 'targetId' => 'zaak-doc-9']];

		$log = $this->runInFull();

		$this->assertCount(1, $this->calls);
		$this->assertSame('d-1', $this->calls[0][1]['id']);
		$this->assertNotSame('delete', $this->calls[0][3]);
		$this->assertSame(['register' => '12', 'schema' => '34'], $this->reads[0]['filters']);
		$this->assertSame('internToExtern', $log['result']['type']);
		$this->assertSame(['found' => 2, 'skipped' => 1, 'updated' => 1, 'invalid' => 0], array_intersect_key($log['result']['objects'], array_flip(['found', 'skipped', 'updated', 'invalid'])));
		$this->assertCount(1, $this->persisted);
	}//end testReadyObjectsArePushedAndDeliveredOnesAreLeftAlone()

	/**
	 * A failing object is counted and the run goes on to the next one.
	 *
	 * @return void
	 */
	public function testAFailingObjectIsCountedAndTheRunGoesOn(): void {
		$this->objects = [
			['id' => 'd-1', 'deliveryStatus' => 'ready_for_writeback', 'explode' => true],
			['id' => 'd-2', 'deliveryStatus' => 'ready_for_writeback'],
		];

		$log = $this->runInFull();

		$this->assertCount(1, $this->calls);
		$this->assertSame('d-2', $this->calls[0][1]['id']);
		$this->assertSame(1, $log['result']['objects']['invalid']);
		$this->assertSame(1, $log['result']['objects']['updated']);
	}//end testAFailingObjectIsCountedAndTheRunGoesOn()

	/**
	 * The run reads past the first page.
	 *
	 * @return void
	 */
	public function testTheRunReadsEveryPage(): void {
		for ($index = 0; $index < 150; $index++) {
			$this->objects[] = ['id' => 'd-' . $index, 'deliveryStatus' => 'ready_for_writeback'];
		}

		$log = $this->runInFull();

		$this->assertCount(150, $this->calls);
		$this->assertSame([0, 100], array_column($this->reads, 'offset'));
		$this->assertSame(150, $log['result']['objects']['found']);
	}//end testTheRunReadsEveryPage()

	/**
	 * A test run passes isTest down, so nothing is written.
	 *
	 * @return void
	 */
	public function testATestRunPassesIsTestDown(): void {
		$this->objects = [['id' => 'd-1', 'deliveryStatus' => 'ready_for_writeback']];

		$this->runInFull(isTest: true);

		$this->assertCount(1, $this->calls);
		$this->assertTrue($this->calls[0][2]);
	}//end testATestRunPassesIsTestDown()
	/**
	 * The Run button sends an empty data body; that is still a full run.
	 *
	 * @return void
	 */
	public function testTheRunButtonsEmptyDataIsAFullRun(): void {
		$this->objects = [['id' => 'd-1', 'deliveryStatus' => 'ready_for_writeback']];

		$log = $this->runInFull(data: []);

		$this->assertCount(1, $this->calls);
		$this->assertSame('internToExtern', $log['result']['type']);
	}//end testTheRunButtonsEmptyDataIsAFullRun()
}//end class
