<?php

/**
 * SynchronizationService: the contract store and the buffered write flush.
 *
 * Contracts are read and written through the extracted
 * SynchronizationContractService when the container provides it, and straight
 * against OpenRegister otherwise. These tests drive both routes, the sub-object
 * contract helpers, origin-id replacement, and the end-of-page flush that writes
 * buffered target objects first and their contracts second.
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

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\ContractIdentity;
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\RetentionSettings;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationContractLogService;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\SystemWrite;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\BulkSaveOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCA\OpenRegister\Service\SystemOperationContext;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use RuntimeException;

/**
 * Contract reads/writes, sub-object contracts and the write flush.
 */
#[CoversClass(SynchronizationService::class)]
#[UsesClass(ContractIdentity::class)]
#[UsesClass(RegisterSave::class)]
#[UsesClass(RetentionSettings::class)]
#[UsesClass(SystemWrite::class)]
class SynchronizationServiceContractStoreTest extends TestCase {

	private const UUID_ORIGIN = '80c24f50-4dc9-4937-b99e-9c253b5dfe8a';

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
	 * Services the container hands out, keyed by id.
	 *
	 * @var array<string, mixed>
	 */
	private array $containerServices = [];

	/**
	 * Build the service with the current container services.
	 *
	 * @return SynchronizationService
	 */
	private function service(): SynchronizationService {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id) => ($this->containerServices[$id] ?? null)
		);

		return new SynchronizationService(
			$this->createMock(CallService::class),
			$this->createMock(MappingService::class),
			$container,
			$this->orObjectService,
			$this->createMock(ObjectService::class),
			$this->logger,
			$this->createMock(SynchronizationLogService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class)
		);

	}//end service()

	/**
	 * Set up the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = $this->createMock(OrObjectService::class);
		$this->logger = $this->createMock(LoggerInterface::class);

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
	 * Invoke a private method.
	 *
	 * @param SynchronizationService $service The service.
	 * @param string                 $name    The method.
	 * @param array                  $args    Named arguments.
	 *
	 * @return mixed
	 */
	private function call(SynchronizationService $service, string $name, array $args): mixed {
		return (new ReflectionClass(SynchronizationService::class))->getMethod($name)->invokeArgs($service, $args);

	}//end call()

	/**
	 * Serve contract reads from the given rows, keyed by origin id.
	 *
	 * @param array<string, array> $byOrigin Contract payloads per origin id.
	 *
	 * @return void
	 */
	private function contractsByOrigin(array $byOrigin): void {
		$this->orObjectService->method('findAll')->willReturnCallback(
			function (array $config = []) use ($byOrigin) {
				$this->assertSame('synchronization_contract', $config['filters']['schema']);
				$rows = ($byOrigin[$config['filters']['originId']] ?? []);
				return ['results' => array_map(fn (array $row) => $this->entity(payload: $row), $rows)];
			}
		);

	}//end contractsByOrigin()

	/**
	 * Record every saveObject() and answer with the saved payload plus its upsert uuid.
	 *
	 * @param array $saves Receives [object, schema, uuid] per save.
	 *
	 * @return void
	 */
	private function recordSaves(array &$saves): void {
		$this->orObjectService->method('saveObject')->willReturnCallback(
			function ($object, $options) use (&$saves) {
				$saves[] = [$object, $options->target->schema, $options->uuid];
				return $this->entity(payload: $object + ['id' => $options->uuid]);
			}
		);

	}//end recordSaves()

	/**
	 * Without the contract service, a contract is read straight from OpenRegister;
	 * a missing one is a DoesNotExistException.
	 *
	 * @return void
	 */
	public function testAContractIsReadFromOpenRegisterAndAMissingOneThrows(): void {
		$this->orObjectService->method('find')->willReturnCallback(
			function ($id, $options) {
				$this->assertSame(['integriq', 'synchronization_contract'], [$options->register, $options->schema]);
				if ($id !== 'c-1') {
					return null;
				}

				return $this->entity(payload: ['id' => 'c-1']);
			}
		);
		$service = $this->service();

		$this->assertSame(['id' => 'c-1'], $this->call($service, 'findContract', ['id' => 'c-1']));

		$this->expectException(DoesNotExistException::class);
		$this->call($service, 'findContract', ['id' => 'c-2']);

	}//end testAContractIsReadFromOpenRegisterAndAMissingOneThrows()

	/**
	 * With the contract service wired, every contract read and write goes through it.
	 *
	 * @return void
	 */
	public function testTheContractServiceIsUsedWhenTheContainerProvidesIt(): void {
		$contracts = $this->createMock(SynchronizationContractService::class);
		$contracts->expects($this->once())->method('findObject')->with('c-1')->willReturn($this->entity(payload: ['id' => 'c-1']));
		$contracts->expects($this->once())->method('persist')->with(['a' => 1], true)->willReturn(['persisted' => true]);
		$contracts->expects($this->once())->method('createFromArray')->with(['b' => 2])->willReturn(['created' => true]);
		$contracts->expects($this->once())->method('updateFromArray')->with('c-1', ['c' => 3])->willReturn(['updated' => true]);
		$this->containerServices[SynchronizationContractService::class] = $contracts;
		$this->orObjectService->expects($this->never())->method('find');
		$this->orObjectService->expects($this->never())->method('saveObject');

		$service = $this->service();

		$this->assertSame(['id' => 'c-1'], $this->call($service, 'findContract', ['id' => 'c-1']));
		$this->assertSame(['persisted' => true], $this->call($service, 'persistContract', ['contract' => ['a' => 1], 'ensureUuid' => true]));
		$this->assertSame(['created' => true], $this->call($service, 'createContractFromArray', ['object' => ['b' => 2]]));
		$this->assertSame(['updated' => true], $this->call($service, 'updateContractFromArray', ['id' => 'c-1', 'object' => ['c' => 3]]));

	}//end testTheContractServiceIsUsedWhenTheContainerProvidesIt()

	/**
	 * Creating keeps a given uuid and version and drops a legacy id; an update bumps
	 * the patch version, starts an unversioned contract at 0.0.1, keeps an explicit
	 * version, and upserts on the stored identity.
	 *
	 * @return void
	 */
	public function testCreateAndUpdateManageVersionAndIdentity(): void {
		$stored = [
			'c-1' => ['id' => 'c-1', 'version' => '1.2.3', 'originId' => 'o'],
			'c-2' => ['id' => 'c-2', 'originId' => 'p'],
		];
		$this->orObjectService->method('find')->willReturnCallback(fn ($id) => $this->entity(payload: $stored[$id]));
		$saves = [];
		$this->recordSaves(saves: $saves);
		$service = $this->service();

		$this->call($service, 'createContractFromArray', ['object' => ['id' => 4, 'uuid' => 'u-1', 'version' => '2.0.0']]);
		$this->call($service, 'updateContractFromArray', ['id' => 'c-1', 'object' => ['targetId' => 't']]);
		$this->call($service, 'updateContractFromArray', ['id' => 'c-2', 'object' => ['targetId' => 't']]);
		$this->call($service, 'updateContractFromArray', ['id' => 'c-1', 'object' => ['version' => '9.9.9']]);

		$this->assertSame(
			[
				[['uuid' => 'u-1', 'version' => '2.0.0'], 'synchronization_contract', 'u-1'],
				[['version' => '1.2.4', 'originId' => 'o', 'targetId' => 't'], 'synchronization_contract', 'c-1'],
				[['originId' => 'p', 'targetId' => 't', 'version' => '0.0.1'], 'synchronization_contract', 'c-2'],
				[['version' => '9.9.9', 'originId' => 'o'], 'synchronization_contract', 'c-1'],
			],
			$saves
		);

	}//end testCreateAndUpdateManageVersionAndIdentity()

	/**
	 * Persisting keeps a loaded contract's identity (its `id`), mints one only when
	 * there is none, and never sends a legacy int id.
	 *
	 * @return void
	 */
	public function testPersistKeepsAnExistingIdentityAndMintsOnlyWhenMissing(): void {
		$saves = [];
		$this->recordSaves(saves: $saves);
		$service = $this->service();

		$this->call($service, 'persistContract', ['contract' => ['id' => 'c-1', 'originId' => 'o'], 'ensureUuid' => true]);
		$this->call($service, 'persistContract', ['contract' => ['id' => 12, 'originId' => 'p'], 'ensureUuid' => true]);
		$this->call($service, 'persistContract', ['contract' => ['originId' => 'q']]);

		$this->assertSame([['originId' => 'o'], 'synchronization_contract', 'c-1'], $saves[0]);
		$this->assertArrayNotHasKey('id', $saves[1][0]);
		$this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', $saves[1][2]);
		$this->assertSame($saves[1][2], $saves[1][0]['uuid']);
		$this->assertSame([['originId' => 'q'], 'synchronization_contract', null], $saves[2]);

	}//end testPersistKeepsAnExistingIdentityAndMintsOnlyWhenMissing()

	/**
	 * Duplicate contracts for one (synchronization, origin) pair are surfaced and
	 * logged, never removed; zero or one contract is not a duplicate.
	 *
	 * @return void
	 */
	public function testDuplicateContractsAreSurfacedNotRemoved(): void {
		$this->contractsByOrigin(byOrigin: ['dup' => [['id' => 'c-1'], ['uuid' => 'c-2']], 'one' => [['id' => 'c-3']]]);
		$this->orObjectService->expects($this->never())->method('deleteObject');
		$this->logger->expects($this->once())->method('warning')->with(
			$this->stringContains('NOT auto-deleted'),
			['synchronizationId' => 's', 'originId' => 'dup', 'contractIds' => ['c-1', 'c-2'], 'count' => 2]
		);
		$service = $this->service();

		$this->assertSame([], $this->call($service, 'detectDuplicateContracts', ['synchronizationId' => 's', 'originId' => 'one']));
		$this->assertSame(
			[['id' => 'c-1'], ['uuid' => 'c-2']],
			$this->call($service, 'detectDuplicateContracts', ['synchronizationId' => 's', 'originId' => 'dup'])
		);

	}//end testDuplicateContractsAreSurfacedNotRemoved()

	/**
	 * An origin id is replaced by its contract's target id, directly or embedded in
	 * a URL; values without a contract, or with an empty target, stay as they are.
	 * Nested objects and lists follow the config tree.
	 *
	 * @return void
	 */
	public function testRelatedOriginIdsAreReplacedByTheirTargetIds(): void {
		$this->contractsByOrigin(
			byOrigin: [
				'zaak-1' => [['targetId' => 'T-1']],
				self::UUID_ORIGIN => [['targetId' => 'T-UUID']],
				'empty' => [['targetId' => '']],
				'rol-1' => [['targetId' => 'R-1']],
			]
		);
		$service = $this->service();

		$result = $service->replaceRelatedOriginIds(
			object: [
				'zaak' => 'zaak-1',
				'link' => 'https://api.example/zaken/' . self::UUID_ORIGIN,
				'plain' => 'not-a-contract',
				'blank' => 'empty',
				'untouched' => 'zaak-1',
				'nested' => ['ref' => 'zaak-1'],
				'rollen' => [['ref' => 'rol-1'], ['ref' => 'nope']],
			],
			config: [
				'zaak' => 'true',
				'link' => 'true',
				'plain' => 'true',
				'blank' => 'true',
				'absent' => 'true',
				'nested' => ['ref' => 'true'],
				'rollen' => ['ref' => 'true'],
			]
		);

		$this->assertSame(
			[
				'zaak' => 'T-1',
				'link' => 'https://api.example/zaken/T-UUID',
				'plain' => 'not-a-contract',
				'blank' => 'empty',
				'untouched' => 'zaak-1',
				'nested' => ['ref' => 'T-1'],
				'rollen' => [['ref' => 'R-1'], ['ref' => 'nope']],
			],
			$result
		);

	}//end testRelatedOriginIdsAreReplacedByTheirTargetIds()

	/**
	 * In id-replacement mode only `id` is rewritten, from `originId`, when a contract
	 * maps it; leaf values are left alone.
	 *
	 * @return void
	 */
	public function testReplacingTheIdUsesTheOriginIdsContract(): void {
		$this->contractsByOrigin(byOrigin: ['zaak-1' => [['targetId' => 'T-1']]]);
		$service = $this->service();

		$this->assertSame(
			['id' => 'T-1', 'originId' => 'zaak-1', 'ref' => 'zaak-1'],
			$service->replaceRelatedOriginIds(
				object: ['id' => 'old', 'originId' => 'zaak-1', 'ref' => 'zaak-1'],
				config: ['id' => 'true', 'ref' => 'true'],
				replaceIdWithTargetId: true
			)
		);
		$this->assertSame(
			['id' => 'old', 'originId' => 'unmapped'],
			$service->replaceRelatedOriginIds(
				object: ['id' => 'old', 'originId' => 'unmapped'],
				config: ['id' => 'true'],
				replaceIdWithTargetId: true
			)
		);

	}//end testReplacingTheIdUsesTheOriginIdsContract()

	/**
	 * Sub-objects carrying an originId get a contract: a new one is minted for an
	 * unknown origin, an existing one is updated in place, nested sub-objects are
	 * followed, a scalar property is skipped, and every contract written gets a contract log entry.
	 *
	 * @return void
	 */
	public function testSubObjectsGetContractsCreatedOrUpdated(): void {
		$this->contractsByOrigin(byOrigin: ['known' => [['id' => 'c-known', 'version' => '0.0.1']]]);
		$this->orObjectService->method('find')->willReturnCallback(
			fn ($id) => $this->entity(payload: ['id' => $id, 'version' => '0.0.1'])
		);
		$saves = [];
		$this->recordSaves(saves: $saves);

		$logged = [];
		$logService = $this->createMock(SynchronizationContractLogService::class);
		$logService->method('createFromArray')->willReturnCallback(
			function (array $object) use (&$logged) {
				$logged[] = [$object['synchronizationId'], $object['synchronizationContractId'], $object['target']['originId']];
				return $object;
			}
		);
		$this->containerServices[SynchronizationContractLogService::class] = $logService;

		$this->call(
			$this->service(),
			'updateContractsForSubObjects',
			[
				'subObjectsConfig' => [
					'status' => ['subObjects' => ['type' => []]],
					'rollen' => ['subObjects' => ['adres' => []]],
					'missing' => [],
					'note' => [],
				],
				'synchronizationId' => 'sync-1',
				'targetObject' => [
					'status' => ['originId' => 'new-status', 'id' => ['id' => 'T-status'], 'type' => ['originId' => 'new-type', 'id' => 'T-type']],
					'rollen' => [
						['originId' => 'known', 'id' => 'T-rol', 'adres' => ['originId' => 'new-adres', 'id' => 'T-adres']],
						'not-an-object',
					],
					'note' => 'a scalar, skipped',
				],
			]
		);

		$written = array_map(fn (array $save) => [$save[0]['originId'], $save[0]['targetId'], $save[0]['synchronizationId']], $saves);
		$this->assertSame(
			[
				['new-status', 'T-status', 'sync-1'],
				['new-type', 'T-type', 'sync-1'],
				['known', 'T-rol', 'sync-1'],
				['new-adres', 'T-adres', 'sync-1'],
			],
			$written
		);
		// The known contract was upserted on its own identity with a bumped version.
		$this->assertSame(['c-known', '0.0.2'], [$saves[2][2], $saves[2][0]['version']]);
		$this->assertSame('c-known', $logged[2][1]);
		$this->assertSame(['new-status', 'new-type', 'known', 'new-adres'], array_column($logged, 2));
		$this->assertSame(['sync-1'], array_values(array_unique(array_column($logged, 0))));

	}//end testSubObjectsGetContractsCreatedOrUpdated()

	/**
	 * Before a write, nested sub-objects get the target id their contract records,
	 * so OpenRegister updates them instead of creating copies.
	 *
	 * @return void
	 */
	public function testSubObjectIdsAreTakenFromTheirContracts(): void {
		$this->orObjectService->method('findAll')->willReturnCallback(
			function (array $config = []) {
				$this->assertSame('sync-1', $config['filters']['synchronizationId']);
				return match ($config['filters']['originId']) {
					'zaak-1' => ['results' => [$this->entity(payload: ['targetId' => 'T-zaak'])]],
					'status-1' => ['results' => [$this->entity(payload: ['targetId' => 'T-status'])]],
					default => ['results' => []],
				};
			}
		);

		$result = $this->call(
			$this->service(),
			'updateIdsOnSubObjects',
			[
				'subObjectsConfig' => [],
				'synchronizationId' => 'sync-1',
				'targetObject' => [
					'originId' => 'zaak-1',
					'title' => 'Zaak',
					'status' => ['originId' => 'status-1', 'type' => ['originId' => 'unknown', 'id' => 'keep']],
				],
			]
		);

		$this->assertSame(
			[
				'originId' => 'zaak-1',
				'title' => 'Zaak',
				'status' => ['originId' => 'status-1', 'type' => ['originId' => 'unknown', 'id' => 'keep'], 'id' => 'T-status'],
				'id' => 'T-zaak',
			],
			$result
		);

	}//end testSubObjectIdsAreTakenFromTheirContracts()

	/**
	 * The contract's target id goes on the object to write, and the sub-object ids only when the source configures sub-objects.
	 *
	 * @return void
	 */
	public function testTargetIdsAreSetOnTheObjectToWrite(): void {
		$this->orObjectService->method('findAll')->willReturnCallback(
			fn (array $config = []) => match ($config['filters']['originId']) {
				'status-1' => ['results' => [$this->entity(payload: ['targetId' => 'T-status'])]],
				default => ['results' => []],
			}
		);
		$object = ['originId' => 'zaak-9', 'status' => ['originId' => 'status-1']];

		$withSubObjects = $this->call(
			$this->service(),
			'withTargetIds',
			['contract' => ['targetId' => 'T-contract'], 'synchronization' => ['id' => 'sync-1'], 'sourceConfig' => ['subObjects' => []], 'targetObject' => $object]
		);
		$without = $this->call(
			$this->service(),
			'withTargetIds',
			['contract' => ['targetId' => 'T-contract'], 'synchronization' => ['id' => 'sync-1'], 'sourceConfig' => [], 'targetObject' => $object]
		);
		$fresh = $this->call(
			$this->service(),
			'withTargetIds',
			['contract' => [], 'synchronization' => ['id' => 'sync-1'], 'sourceConfig' => [], 'targetObject' => $object]
		);

		$this->assertSame('T-contract', $withSubObjects['id']);
		$this->assertSame('T-status', $withSubObjects['status']['id']);
		$this->assertSame(['originId' => 'zaak-9', 'status' => ['originId' => 'status-1'], 'id' => 'T-contract'], $without);
		$this->assertSame($object, $fresh);
	}//end testTargetIdsAreSetOnTheObjectToWrite()

	/**
	 * Set the private write buffers.
	 *
	 * @param SynchronizationService $service   The service.
	 * @param array                  $groups    The target write groups.
	 * @param array                  $contracts The buffered contracts.
	 *
	 * @return void
	 */
	private function buffer(SynchronizationService $service, array $groups, array $contracts): void {
		$reflection = new ReflectionClass(SynchronizationService::class);
		$reflection->getProperty('targetWriteBuffer')->setValue($service, $groups);
		$reflection->getProperty('contractWriteBuffer')->setValue($service, $contracts);

	}//end buffer()

	/**
	 * The flush writes each target group in bulk (event-less groups inside a system
	 * operation), surfaces rejected rows, then writes the contracts one by one when
	 * no contract service is wired, isolating a contract that fails; the buffers are
	 * left empty.
	 *
	 * @return void
	 */
	public function testTheFlushWritesTargetsFirstThenContracts(): void {
		$order = [];
		$this->orObjectService->expects($this->exactly(2))->method('saveObjects')->willReturnCallback(
			function (array $objects, BulkSaveOptions $options) use (&$order) {
				$order[] = ['targets', $options->defaults->schema, count($objects), (new SystemOperationContext())->isActive()];
				if ($options->defaults->schema === 'zaak') {
					return ['statistics' => ['saved' => 1, 'invalid' => 1], 'invalid' => [['error' => 'title missing']]];
				}

				return ['statistics' => ['saved' => 1]];
			}
		);
		$this->orObjectService->method('saveObject')->willReturnCallback(
			function ($object) use (&$order) {
				$order[] = ['contract', $object['originId']];
				if ($object['originId'] === 'bad') {
					throw new RuntimeException('constraint');
				}

				return $this->entity(payload: $object);
			}
		);

		$warnings = [];
		$this->logger->method('warning')->willReturnCallback(
			function (string $message, array $context = []) use (&$warnings) {
				$warnings[] = $context;
			}
		);
		$this->logger->expects($this->once())->method('error')->with(
			$this->stringContains('Could not persist a buffered synchronization contract'),
			['originId' => 'bad', 'targetId' => 'T-2', 'exception' => 'constraint']
		);

		$service = $this->service();
		$group = ['register' => 'r', 'validation' => false, 'audit' => false];
		$this->buffer(
			service: $service,
			groups: [
				$group + ['schema' => 'zaak', 'events' => false, 'rows' => [['a'], ['b']]],
				$group + ['schema' => 'empty', 'events' => true, 'rows' => []],
				$group + ['schema' => 'rol', 'events' => true, 'rows' => [['c']]],
			],
			contracts: [['originId' => 'good', 'targetId' => 'T-1'], ['originId' => 'bad', 'targetId' => 'T-2']]
		);

		$this->call($service, 'flushWriteBuffers', []);

		$this->assertSame(
			[
				['targets', 'zaak', 2, true],
				['targets', 'rol', 1, false],
				['contract', 'good'],
				['contract', 'bad'],
			],
			$order
		);
		$this->assertSame(
			['target' => 'r/zaak', 'requested' => 2, 'saved' => 1, 'updated' => 0, 'invalid' => 1, 'errors' => 0, 'firstError' => 'title missing'],
			$warnings[0]
		);

		$reflection = new ReflectionClass(SynchronizationService::class);
		$this->assertSame([], $reflection->getProperty('targetWriteBuffer')->getValue($service));
		$this->assertSame([], $reflection->getProperty('contractWriteBuffer')->getValue($service));

	}//end testTheFlushWritesTargetsFirstThenContracts()

	/**
	 * With the contract service wired, contracts go in one bulk write; rejected rows
	 * are logged as an error, and a bulk write that throws falls back to one write
	 * per contract.
	 *
	 * @return void
	 */
	public function testContractsAreBulkWrittenThroughTheContractService(): void {
		$contracts = $this->createMock(SynchronizationContractService::class);
		$contracts->expects($this->exactly(2))->method('persistBulk')->willReturnOnConsecutiveCalls(
			['statistics' => ['saved' => 1, 'errors' => 1], 'errors' => ['duplicate uuid']],
			$this->throwException(new RuntimeException('bulk failed'))
		);
		$persisted = [];
		$contracts->method('persist')->willReturnCallback(
			function (array $contract, bool $ensureUuid) use (&$persisted) {
				$persisted[] = [$contract['originId'], $ensureUuid];
				return $contract;
			}
		);
		$this->containerServices[SynchronizationContractService::class] = $contracts;

		$this->logger->expects($this->once())->method('error')->with(
			$this->stringContains('Bulk contract write rejected rows'),
			['requested' => 2, 'saved' => 1, 'updated' => 0, 'invalid' => 0, 'errors' => 1, 'firstError' => 'duplicate uuid']
		);
		$this->logger->expects($this->once())->method('warning')->with(
			'Bulk contract write threw; falling back to one write per contract.',
			['count' => 2, 'exception' => 'bulk failed']
		);

		$service = $this->service();
		$batch = [['originId' => 'a'], ['originId' => 'b']];

		$this->call($service, 'writeContractBatch', ['contracts' => []]);
		$this->call($service, 'writeContractBatch', ['contracts' => $batch]);
		$this->assertSame([], $persisted, 'A bulk write that returned must not be repeated per contract.');

		$this->call($service, 'writeContractBatch', ['contracts' => $batch]);
		$this->assertSame([['a', true], ['b', true]], $persisted);

	}//end testContractsAreBulkWrittenThroughTheContractService()

	/**
	 * After the target write a contract is always persisted, rules or not (REQ-021),
	 * and a save that fails fails the item with a reason naming the written target.
	 *
	 * It used to be persisted before the after-rules only when there were some, and
	 * a failing save was only logged, so the next run wrote the object again.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
	 */
	public function testTheContractIsPersistedAfterTheWriteAndAFailedSaveFailsTheItem(): void {
		$this->orObjectService->expects($this->exactly(2))->method('saveObject')->willReturnOnConsecutiveCalls(
			$this->entity(payload: ['persisted' => true]),
			$this->throwException(new RuntimeException('offline'))
		);
		$service = $this->service();
		$finalize = fn (array $contract) => $this->call($service, 'finalizeContract', ['contract' => $contract]);

		$this->assertSame(['persisted' => true], $finalize(['originId' => 'o', 'targetId' => 't']));

		try {
			$finalize(['originId' => 'o', 'targetId' => 't', 'uuid' => 'u-1']);
			$this->fail('A contract that cannot be saved must fail its item');
		} catch (RuntimeException $exception) {
			$this->assertStringContainsString('The target object t was written', $exception->getMessage());
			$this->assertSame('offline', $exception->getPrevious()?->getMessage());
		}

	}//end testTheContractIsPersistedAfterTheWriteAndAFailedSaveFailsTheItem()

	/**
	 * getSynchronization() without an id returns the first match of the filters,
	 * and throws when nothing matches.
	 *
	 * @return void
	 */
	public function testGetSynchronizationByFilters(): void {
		$first = $this->entity(payload: ['id' => 's-1']);
		$this->orObjectService->method('findAll')->willReturnCallback(
			function (array $config = []) use ($first) {
				$this->assertSame('synchronization', $config['filters']['schema']);
				if (($config['filters']['sourceId'] ?? null) !== '1/2') {
					return ['results' => []];
				}

				return ['results' => [$first, $this->entity(payload: [])]];
			}
		);
		$service = $this->service();

		$this->assertSame($first, $service->getSynchronization(filters: ['sourceId' => '1/2']));

		$this->expectException(DoesNotExistException::class);
		$service->getSynchronization(filters: ['sourceId' => '9/9']);

	}//end testGetSynchronizationByFilters()

}//end class
