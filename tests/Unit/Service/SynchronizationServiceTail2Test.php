<?php

/**
 * Remaining branches of SynchronizationService: buffered writes, failed pages,
 * the extend_input rule, file-fetch isolation and the gated mapping pickup.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/synchronization-engine/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\FilePickup;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\FilePickupSynchronization;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileClient;
use OCA\Integriq\Service\Adapter\DataInfra\RemoteFiles\RemoteFileEntry;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\Synchronization\ExternSyncRun;
use OCA\Integriq\Service\Synchronization\FileFetchRequest;
use OCA\Integriq\Service\Synchronization\OpenRegisterTargetWrite;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationContractServiceInterface;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationRunLog;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\BulkSaveOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCA\OpenRegister\Service\SystemOperationContext;
use OCP\Files\IRootFolder;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

/**
 * Branches of the synchronization engine the other suites leave untouched.
 */
#[CoversClass(\OCA\Integriq\Service\SynchronizationService::class)]
class SynchronizationServiceTail2Test extends TestCase {

	/**
	 * @var OrObjectService&MockObject
	 */
	private $orObjectService;

	/**
	 * @var ObjectService&MockObject
	 */
	private $objectService;

	/**
	 * @var LoggerInterface&MockObject
	 */
	private $logger;

	/**
	 * @var SynchronizationService
	 */
	private SynchronizationService $service;

	/**
	 * Build the service over doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->objectService = $this->createMock(ObjectService::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->service = new SynchronizationService(
			$this->createMock(CallService::class),
			$this->createMock(MappingService::class),
			$this->createMock(ContainerInterface::class),
			$this->orObjectService,
			$this->objectService,
			$this->logger,
			$this->createMock(SynchronizationLogService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class),
		);
	}//end setUp()

	/**
	 * Reset the re-entry guard so one test cannot leak into the next.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		(new ReflectionClass(SynchronizationService::class))->setStaticPropertyValue('syncChainStack', []);
		parent::tearDown();
	}//end tearDown()

	/**
	 * Invoke a private method of the service.
	 *
	 * @param string $method The method.
	 * @param array  $args   Named arguments.
	 *
	 * @return mixed
	 */
	private function call(string $method, array $args=[]): mixed {
		return (new ReflectionMethod(SynchronizationService::class, $method))->invokeArgs($this->service, $args);
	}//end call()

	/**
	 * Read a private property of the service.
	 *
	 * @param string $name The property.
	 *
	 * @return mixed
	 */
	private function read(string $name): mixed {
		return (fn () => $this->$name)->call($this->service);
	}//end read()

	/**
	 * Write a private property of the service.
	 *
	 * @param string $name  The property.
	 * @param mixed  $value The value.
	 *
	 * @return void
	 */
	private function write(string $name, mixed $value): void {
		(function () use ($name, $value): void {
			$this->$name = $value;
		})->call($this->service);
	}//end write()

	/**
	 * A buffered row whose contract has no target id gets a uuid derived from
	 * the synchronization and origin, so a re-run lands on the same object.
	 *
	 * @return void
	 */
	public function testABufferedRowWithoutTargetIdGetsADerivedUuid(): void {
		$write = new OpenRegisterTargetWrite(contract: ['originId' => 'origin-7', 'targetId' => ''], synchronization: ['id' => 'sync-7']);
		$write->register = '3';
		$write->schema = '9';
		$write->targetObject = ['title' => 'Seven'];

		$contract = $this->call('bufferTargetSave', ['write' => $write]);

		$expected = (string)Uuid::v5(Uuid::fromString('6f9a1f8e-4a2b-5c3d-9e7f-1b2c3d4e5f60'), 'sync-7|origin-7');
		$this->assertSame($expected, $contract['targetId']);
		$this->assertSame('create', $contract['targetLastAction']);

		$buffer = $this->read('targetWriteBuffer');
		$this->assertSame(['title' => 'Seven', 'id' => $expected], $buffer['3/9']['rows'][$expected]);
	}//end testABufferedRowWithoutTargetIdGetsADerivedUuid()

	/**
	 * Recording an item once the write buffer is full flushes it in one bulk save.
	 *
	 * @return void
	 */
	public function testAFullWriteBufferIsFlushedWhenAnItemIsRecorded(): void {
		$rows = [];
		for ($index = 0; $index < 500; $index++) {
			$rows['uuid-' . $index] = ['id' => 'uuid-' . $index];
		}

		$this->write(
			'targetWriteBuffer',
			['3/9' => ['register' => '3', 'schema' => '9', 'validation' => true, 'events' => true, 'audit' => true, 'rows' => $rows]]
		);

		$this->orObjectService->expects($this->once())->method('saveObjects')->willReturnCallback(
			function (array $objects, BulkSaveOptions $options): array {
				$this->assertCount(500, $objects);
				$this->assertSame('9', $options->defaults->schema);
				return ['statistics' => ['invalid' => 0, 'errors' => 0]];
			}
		);

		$run = new ExternSyncRun();
		$this->call('recordExternItemResult', ['run' => $run, 'processResult' => ['result' => ['objects' => []], 'targetId' => 'target-1']]);

		$this->assertSame(['target-1'], $run->targetIds);
		$this->assertSame([], $this->read('targetWriteBuffer'));
	}//end testAFullWriteBufferIsFlushedWhenAnItemIsRecorded()

	/**
	 * With `events: false` the single-object write runs inside the system-operation context.
	 *
	 * @return void
	 */
	public function testAWriteWithoutEventsRunsAsASystemWrite(): void {
		$inContext = null;
		$this->orObjectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function () use (&$inContext): ObjectEntity {
				$inContext = (new SystemOperationContext())->isActive();
				return new ObjectEntity();
			}
		);

		$write = new OpenRegisterTargetWrite(contract: ['targetId' => 't-1'], synchronization: []);
		$write->sourceConfig = ['events' => false];
		$write->register = '1';
		$write->schema = '2';

		$this->assertInstanceOf(ObjectEntity::class, $this->call('writeTargetObject', ['write' => $write]));
		$this->assertTrue($inContext);
	}//end testAWriteWithoutEventsRunsAsASystemWrite()

	/**
	 * A failed page is reported incomplete with its reason and status.
	 *
	 * @return void
	 */
	public function testAFailedPageIsReportedIncomplete(): void {
		$callLog = new ObjectEntity();
		$callLog->setUuid('call-1');
		$callLog->setObject(['statusCode' => 503, 'response' => ['body' => 'down', 'headers' => [], 'encoding' => 'UTF-8']]);
		$this->write('pagePrefetch', [1 => $callLog]);

		$page = $this->call(
			'fetchSinglePage',
			[
				'source' => ['location' => 'https://source.example'],
				'endpoint' => '/items',
				'config' => ['pagination' => ['index' => 1, 'page' => 1]],
				'synchronization' => ['sourceConfig' => ['resultsPosition' => '_root']],
			]
		);

		$this->assertSame(
			['objects' => [], 'complete' => false, 'failureReason' => 'page_fetch_failed', 'failureStatus' => 503, 'pagesFetched' => 1],
			$page
		);
	}//end testAFailedPageIsReportedIncomplete()

	/**
	 * An extend_input rule replaces the record by the object fetched with its extends.
	 *
	 * @return void
	 */
	public function testAnExtendInputRuleReplacesTheRecordByTheExtendedObject(): void {
		$rule = $this->createMock(ObjectEntity::class);
		$rule->method('jsonSerialize')->willReturn(
			[
				'name' => 'extend',
				'type' => 'extend_input',
				'timing' => 'before',
				'configuration' => ['extend_input' => ['properties' => 'zaak,status', 'fetchObject' => true]],
			]
		);
		$this->orObjectService->method('find')->willReturn($rule);

		$extended = $this->createMock(ObjectEntity::class);
		$extended->method('jsonSerialize')->willReturn(['id' => 'obj-1', 'zaak' => ['title' => 'Z']]);
		$openRegister = $this->createMock(OrObjectService::class);
		$openRegister->expects($this->once())->method('find')->willReturnCallback(
			function (string $id, ObjectFindOptions $options) use ($extended): ObjectEntity {
				$this->assertSame('obj-1', $id);
				$this->assertSame(['zaak', 'status'], $options->extend);
				return $extended;
			}
		);
		$this->objectService->method('getOpenRegisters')->willReturn($openRegister);

		$result = $this->call(
			'processRules',
			['synchronization' => ['name' => 's', 'actions' => ['rule-1']], 'data' => ['id' => 'obj-1', 'zaak' => 'z-1'], 'timing' => 'before']
		);

		$this->assertSame(['id' => 'obj-1', 'zaak' => ['title' => 'Z']], $result);
	}//end testAnExtendInputRuleReplacesTheRecordByTheExtendedObject()

	/**
	 * A failure escaping a single-file fetch is logged and never reaches the caller.
	 *
	 * @return void
	 */
	public function testAFailureEscapingAFileFetchIsLoggedNotThrown(): void {
		$this->logger->method('warning')->willThrowException(new RuntimeException('log store unavailable'));
		$errors = [];
		$this->logger->method('error')->willReturnCallback(
			function (string $message) use (&$errors): void {
				$errors[] = $message;
			}
		);

		$this->call(
			'executeAsyncFileFetching',
			['request' => new FileFetchRequest(source: [], config: [], endpoint: '/documents//download', objectId: 'obj-1', ruleId: 42)]
		);

		$this->assertSame(['Async file fetching failed for rule 42: log store unavailable'], $errors);
		$this->assertSame(1, $this->read('fileFetchSkipped'));
	}//end testAFailureEscapingAFileFetchIsLoggedNotThrown()

	/**
	 * A failure of the fetch window itself is logged and the object still gets its file names.
	 *
	 * @return void
	 */
	public function testAFailedFetchWindowIsLoggedAndContained(): void {
		$errors = [];
		$this->logger->method('error')->willReturnCallback(
			function (string $message) use (&$errors): void {
				$errors[] = $message;
				if (str_starts_with($message, 'Failed to dispatch') === true) {
					throw new RuntimeException('log store unavailable');
				}
			}
		);

		$request = new FileFetchRequest(source: [], config: [], endpoint: [], objectId: 'obj-1', ruleId: 1);
		$names = $this->call('fetchFilesConcurrently', ['request' => $request, 'items' => [['endpoint' => null]]]);

		$this->assertSame([], $names);
		$this->assertSame('Concurrent file fetching for this object failed: log store unavailable', end($errors));
	}//end testAFailedFetchWindowIsLoggedAndContained()

	/**
	 * A gated mapping pickup pauses for approval after reading the files and writes nothing.
	 *
	 * @return void
	 */
	public function testAGatedMappingPickupPausesBeforeWriting(): void {
		$source = new ObjectEntity();
		$source->setUuid('source-1');
		$source->setObject(['type' => 'sftp', 'location' => 'sftp://sftp.example.nl', 'isEnabled' => true]);
		$source->setOrganisation('org-a');

		$orObjectService = ObjectServiceMockBuilder::make($this);
		$orObjectService->method('find')->willReturn($source);
		$orObjectService->expects($this->never())->method('saveObjects');

		$client = $this->createMock(RemoteFileClient::class);
		$client->method('listFiles')->willReturn([new RemoteFileEntry(name: 'besluiten-1.csv', path: 'besluiten-1.csv', size: 10, modifiedAt: 1000)]);
		$client->method('fetch')->willReturnCallback(
			static function (array $source, string $path, $target): void {
				fwrite($target, "id,titel\n1,Eerste\n2,Tweede\n");
			}
		);
		$client->expects($this->never())->method('move');

		$contracts = $this->createMock(SynchronizationContractServiceInterface::class);
		$contracts->method('findAllObjects')->willReturn([]);
		$pickup = new FilePickupSynchronization(
			pickup: new FilePickup(client: $client, logger: $this->createMock(LoggerInterface::class)),
			client: $client,
			contracts: $contracts,
			rootFolder: $this->createMock(IRootFolder::class)
		);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			static fn (string $id): ?object => ($id === FilePickupSynchronization::class) ? $pickup : null
		);

		$messages = [];
		$logs = $this->createMock(SynchronizationLogService::class);
		$logs->method('createFromArray')->willReturnCallback(
			static fn (array $object): SynchronizationRunLog => (new SynchronizationRunLog())->hydrate($object)
		);
		$logs->method('update')->willReturnCallback(
			function (SynchronizationRunLog $log) use (&$messages): SynchronizationRunLog {
				$messages[] = $log->getMessage();
				return $log;
			}
		);

		$callService = $this->createMock(CallService::class);
		$callService->method('applyConfigDot')->willReturnArgument(0);

		$request = new ObjectEntity();
		$request->setUuid('approval-1');
		$gate = $this->createMock(SynchronizationApprovalGate::class);
		$gate->method('resolve')->willReturn(null);
		$gate->expects($this->once())->method('suspendForSynchronization')->willReturn($request);

		$service = new SynchronizationService(
			callService: $callService,
			mappingService: $this->createMock(MappingService::class),
			containerInterface: $container,
			orObjectService: $orObjectService,
			objectService: $this->createMock(ObjectService::class),
			logger: $this->createMock(LoggerInterface::class),
			synchronizationLogService: $logs,
			appConfig: $this->createMock(IAppConfig::class),
			approvalGate: $gate
		);

		$log = $service->synchronize(
			synchronization: [
				'id'           => 'sync-1',
				'sourceType'   => 'sftp',
				'sourceId'     => 'source-1',
				'targetType'   => 'register/schema',
				'@self'        => ['organisation' => 'org-a', 'owner' => 'alice'],
				'sourceConfig' => [
					'pattern' => 'besluiten-*.csv',
					'after' => 'move',
					'archivePath' => 'processed',
					'target' => 'mapping',
					'stableSeconds' => 0,
					'requiresApproval' => true,
				],
			]
		);

		$this->assertSame('pending_approval', end($messages));
		$this->assertSame(2, $log['result']['objects']['found']);
		$this->assertSame(2, $log['result']['objects']['skipped']);
		$this->assertSame(0, $log['result']['objects']['created']);
		$this->assertArrayHasKey('file_pickup', $log['result']['timing']['stages']);
	}//end testAGatedMappingPickupPausesBeforeWriting()
}//end class
