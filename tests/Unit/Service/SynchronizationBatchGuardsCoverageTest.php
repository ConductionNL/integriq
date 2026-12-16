<?php

/**
 * Unit tests for scattered private guards of SynchronizationService.
 *
 * Covers the memory-limit parser, contract index, cursor watermark, extra-data,
 * next-link, prefetch window, rule lookup, claim and tracking-filename guards.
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
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use Exception;
use GuzzleHttp\Promise\FulfilledPromise;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\Synchronization\ExternSyncRun;
use OCA\Integriq\Service\Synchronization\ExtraDataFetch;
use OCA\Integriq\Service\Synchronization\FileFetchRequest;
use OCA\Integriq\Service\Synchronization\FileFetchRun;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Scattered early-return guards of the synchronization engine.
 */
#[CoversClass(SynchronizationService::class)]
class SynchronizationBatchGuardsCoverageTest extends TestCase {

	/**
	 * @var SynchronizationService
	 */
	private SynchronizationService $service;

	/**
	 * @var CallService&MockObject
	 */
	private CallService $callService;

	/**
	 * @var MockObject
	 */
	private MockObject $orObjectService;

	/**
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objectService;

	/**
	 * Build the service over mocks.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();
		$this->callService     = $this->createMock(CallService::class);
		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->objectService   = $this->createMock(ObjectService::class);
		$this->service         = new SynchronizationService(
			$this->callService,
			$this->createMock(MappingService::class),
			$this->createMock(ContainerInterface::class),
			$this->orObjectService,
			$this->objectService,
			$this->createMock(LoggerInterface::class),
			$this->createMock(SynchronizationLogService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class),
		);
	}//end setUp()

	/**
	 * Invoke a private method of the service.
	 *
	 * @param string $method The method name.
	 * @param array  $args   Named arguments.
	 *
	 * @return mixed
	 */
	private function call(string $method, array $args=[]): mixed {
		return (new ReflectionMethod(SynchronizationService::class, $method))->invokeArgs($this->service, $args);
	}//end call()

	/**
	 * Set a private property of the service.
	 *
	 * @param string $name  The property.
	 * @param mixed  $value The value.
	 *
	 * @return void
	 */
	private function setProp(string $name, mixed $value): void {
		(new ReflectionProperty(SynchronizationService::class, $name))->setValue($this->service, $value);
	}//end setProp()

	/**
	 * Read a private property of the service.
	 *
	 * @param string $name The property.
	 *
	 * @return mixed
	 */
	private function getProp(string $name): mixed {
		return (new ReflectionProperty(SynchronizationService::class, $name))->getValue($this->service);
	}//end getProp()

	/**
	 * An OpenRegister entity carrying the given payload.
	 *
	 * @param array $payload The object body.
	 *
	 * @return ObjectEntity
	 */
	private function entity(array $payload): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setObject($payload);
		return $entity;
	}//end entity()

	/**
	 * A kilobyte memory limit is converted to bytes.
	 *
	 * @return void
	 */
	public function testMemoryLimitInKilobytes(): void {
		$previous = ini_get('memory_limit');
		ini_set('memory_limit', '8388608K');
		try {
			$this->assertSame(8388608 * 1024, $this->call('phpMemoryLimitBytes'));
		} finally {
			ini_set('memory_limit', (string)$previous);
		}
	}//end testMemoryLimitInKilobytes()

	/**
	 * A contract without an origin id is left out of the origin index.
	 *
	 * @return void
	 */
	public function testContractIndexSkipsContractsWithoutOriginId(): void {
		$this->orObjectService->expects($this->once())->method('findAll')->willReturn(
			['results' => [$this->entity(['id' => 'no-origin']), $this->entity(['originId' => 'a', 'id' => 'c1'])]]
		);

		$index = $this->call('indexContractsByOrigin', ['synchronizationId' => 's1', 'originIds' => ['a', 'b']]);

		$this->assertSame(['a'], array_keys($index));
		$this->assertSame('c1', $index['a'][0]['id']);
	}//end testContractIndexSkipsContractsWithoutOriginId()

	/**
	 * A scalar source item is indexed under the origin id it is processed
	 * under: wrapped as ['value' => item], as processExternObject() and
	 * buildGateChangeSet() wrap it.
	 *
	 * @return void
	 */
	public function testOriginIdsForIndexWrapsScalarItemsAsValue(): void {
		$synchronization = ['id' => 's1', 'sourceConfig' => ['idPosition' => 'value']];

		$objectList = ['a', 7, ['value' => 'b'], ['other' => 'x']];

		$originIds = $this->call(
			method: 'originIdsForIndex',
			args: ['synchronization' => $synchronization, 'objectList' => $objectList]
		);

		$this->assertSame(expected: ['a', '7', 'b'], actual: $originIds);
	}//end testOriginIdsForIndexWrapsScalarItemsAsValue()

	/**
	 * A non-array row does not take part in the cursor watermark.
	 *
	 * @return void
	 */
	public function testCursorWatermarkIgnoresNonArrayRows(): void {
		$this->assertSame(
			'2026-02-01',
			$this->call(
				'computeCursorWatermark',
				[
					'synchronization' => ['sourceConfig' => ['cursorField' => 'modified']],
					'objectList' => ['scalar', ['modified' => '2026-01-01'], ['modified' => '2026-02-01']],
				]
			)
		);
	}//end testCursorWatermarkIgnoresNonArrayRows()

	/**
	 * When the results location holds no list the extra data is returned as is.
	 *
	 * @return void
	 */
	public function testExtraDataPerResultWithoutAListReturnsTheData(): void {
		$fetch = new ExtraDataFetch(
			synchronization: [],
			config: ['extraDataConfigPerResult' => ['endpoint' => '/x'], 'resultsLocation' => 'meta.count'],
			object: []
		);
		$extra = ['meta' => ['count' => 3]];

		$this->callService->expects($this->never())->method('call');
		$this->assertSame($extra, $this->call('fetchExtraDataPerResult', ['fetch' => $fetch, 'extraData' => $extra]));
	}//end testExtraDataPerResultWithoutAListReturnsTheData()

	/**
	 * Without a current endpoint the next link is returned relative to the source url.
	 *
	 * @return void
	 */
	public function testNextEndpointWithoutCurrentEndpoint(): void {
		$this->assertSame(
			'/items?page=2',
			$this->call('getNextEndpoint', ['body' => ['next' => 'https://api.test/items?page=2'], 'url' => 'https://api.test'])
		);
	}//end testNextEndpointWithoutCurrentEndpoint()

	/**
	 * A non-array parameters value in a database read config becomes an empty list.
	 *
	 * @return void
	 */
	public function testDatabaseReadConfigDropsNonArrayParameters(): void {
		$config = $this->call('databaseReadConfig', ['sourceConfig' => ['statement' => 'SELECT 1', 'parameters' => 'oops', 'pageSize' => '25']]);
		$this->assertSame(['SELECT 1', [], 25], $config);
	}//end testDatabaseReadConfigDropsNonArrayParameters()

	/**
	 * A prefetch window below one still fetches one page ahead.
	 *
	 * @return void
	 */
	public function testPrefetchWindowBelowOneFetchesOnePage(): void {
		$this->callService->method('applyConfigDot')->willReturnArgument(0);
		$sourceEntity = $this->entity(['id' => 7]);
		$this->setProp('resolvedSourceObjects', ['7' => $sourceEntity]);
		$this->setProp('lastPageFromLink', 5);

		$this->callService->expects($this->once())
			->method('callAsync')
			->with($sourceEntity)
			->willReturn(new FulfilledPromise('page-two'));

		$this->call(
			'prefetchRemainingPages',
			[
				'source' => ['id' => 7],
				'endpoint' => '/items',
				'config' => [],
				'synchronization' => ['sourceConfig' => ['maxPages' => 0, 'prefetchConcurrency' => 0]],
				'fromPage' => 2,
			]
		);

		$this->assertSame([2 => 'page-two'], $this->getProp('pagePrefetch'));
	}//end testPrefetchWindowBelowOneFetchesOnePage()

	/**
	 * A failing rule lookup resolves to null for both rule readers.
	 *
	 * @return void
	 */
	public function testRuleLookupFailureIsNull(): void {
		$this->orObjectService->method('find')->willThrowException(new Exception('gone'));

		$this->assertNull($this->service->findRule('rule-1'));
		$this->assertNull($this->call('getRuleById', ['id' => 'rule-1']));
	}//end testRuleLookupFailureIsNull()

	/**
	 * A rule lookup that finds nothing resolves to null for both rule readers.
	 *
	 * @return void
	 */
	public function testRuleLookupMissIsNull(): void {
		$this->orObjectService->expects($this->exactly(2))->method('find')->willReturn(null);

		$this->assertNull($this->service->findRule('rule-1'));
		$this->assertNull($this->call('getRuleById', ['id' => 'rule-1']));
	}//end testRuleLookupMissIsNull()

	/**
	 * A claimed contract that no longer exists cannot be continued.
	 *
	 * @return void
	 */
	public function testTakenClaimThatVanishedIsNull(): void {
		$this->orObjectService->expects($this->once())->method('find')->willThrowException(new DoesNotExistException('gone'));

		$held = null;
		$method = new ReflectionMethod(SynchronizationService::class, 'continueTakenClaim');
		$this->assertNull($method->invokeArgs($this->service, ['uuid' => 'u-1', 'heldTargetId' => &$held]));
		$this->assertNull($held);
	}//end testTakenClaimThatVanishedIsNull()

	/**
	 * An empty filename cannot be tracked.
	 *
	 * @return void
	 */
	public function testEmptyTrackingFilenameIsNull(): void {
		$this->assertNull($this->call('trackingFilenameFor', ['item' => ['filename' => '', 'endpoint' => '/a/b.pdf']]));
		$this->assertSame('b.pdf', $this->call('trackingFilenameFor', ['item' => ['endpoint' => '/a/b.pdf']]));
	}//end testEmptyTrackingFilenameIsNull()

	/**
	 * A failed answer with a non-string body is still reported as a failure.
	 *
	 * @return void
	 */
	public function testFailedAnswerWithNonStringBody(): void {
		$callLog = $this->entity(['statusCode' => 500, 'response' => ['body' => ['not' => 'a string']]]);

		$this->orObjectService->expects($this->never())->method('saveObject');
		$this->assertTrue(
			$this->call('writeBackOnFailedAnswer', ['synchronization' => [], 'contract' => ['originId' => 'o'], 'callLog' => $callLog])
		);
	}//end testFailedAnswerWithNonStringBody()

	/**
	 * An extend_input_fetch_object value that does not read as boolean true does not fetch the object.
	 *
	 * @return void
	 */
	public function testExtendForTargetWithUnrecognisedFetchFlagDoesNotFetch(): void {
		$openRegisters = $this->getMockBuilder(\OCA\OpenRegister\Service\ObjectService::class)
			->disableOriginalConstructor()
			->getMock();
		$openRegisters->expects($this->never())->method('find');
		$mapper = new class {
			/**
			 * No stored object.
			 *
			 * @param mixed $identifier The id.
			 *
			 * @return never
			 */
			public function find(mixed $identifier): never {
				throw new DoesNotExistException('none');
			}
		};
		$openRegisters->method('getMapper')->willReturn($mapper);
		$this->objectService->method('getOpenRegisters')->willReturn($openRegisters);

		$object = ['id' => 'x1', 'zaak' => 'z1'];
		$this->assertSame(
			$object,
			$this->call(
				'extendInternForTarget',
				['targetConfig' => ['extend_input' => 'zaak', 'extend_input_fetch_object' => ''], 'object' => $object]
			)
		);
	}//end testExtendForTargetWithUnrecognisedFetchFlagDoesNotFetch()
	/**
	 * A non-array source config cannot carry a last page.
	 *
	 * @return void
	 */
	public function testLastPageFromBodyNeedsAnArraySourceConfig(): void {
		$this->call('recordLastPageFromBody', ['body' => ['totalPages' => 9, 'pages' => 9], 'synchronization' => ['sourceConfig' => 'nope']]);
		$this->assertNull($this->getProp('lastPageFromLink'));
	}//end testLastPageFromBodyNeedsAnArraySourceConfig()

	/**
	 * Without a remote file client a remote file target cannot be delivered.
	 *
	 * @return void
	 */
	public function testRemoteFileTargetNeedsAClient(): void {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('File delivery is not available on this instance.');
		$this->call(
			'updateTargetRemoteFile',
			['synchronization' => ['targetType' => 'sftp'], 'write' => ['contract' => [], 'targetObject' => [], 'action' => 'save']]
		);
	}//end testRemoteFileTargetNeedsAClient()

	/**
	 * A ZGW document without any file to attach is refused.
	 *
	 * @return void
	 */
	public function testZgwDocumentWithoutFileIsRefused(): void {
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('The object  has no file to deliver to the Documenten API.');
		$this->call('zgwDocumentFile', ['zgw' => [], 'contract' => ['synchronizationId' => 's-1'], 'document' => []]);
	}//end testZgwDocumentWithoutFileIsRefused()

	/**
	 * A failed item whose origin id cannot be read keeps no claimed target.
	 *
	 * @return void
	 */
	public function testFailedItemWithoutOriginIdKeepsNoClaimedTarget(): void {
		$this->setProp('claimedTargetIds', ['o-1' => 't-1']);
		$run = (new ReflectionClass(ExternSyncRun::class))->newInstanceWithoutConstructor();
		$run->synchronization = [];

		$this->call('keepClaimedTargetOfFailedItem', ['run' => $run, 'object' => ['name' => 'no id']]);
		$this->assertSame([], $run->targetIds);

		$this->call('keepClaimedTargetOfFailedItem', ['run' => $run, 'object' => ['id' => 'o-1']]);
		$this->assertSame(['t-1'], $run->targetIds);
	}//end testFailedItemWithoutOriginIdKeepsNoClaimedTarget()

	/**
	 * The fetch admission gate throttles once the concurrency cap is reached.
	 *
	 * @return void
	 */
	public function testFetchAdmissionGateThrottlesAtTheCap(): void {
		$run  = new FileFetchRun(
			request: new FileFetchRequest(source: [], config: [], endpoint: '/f', objectId: null, ruleId: 1),
			limits: ['concurrency' => 2, 'byteBudget' => 0]
		);
		$gate = $this->call('buildFetchAdmissionGate', ['run' => $run]);

		$this->assertSame(2, $gate(1));
		$this->assertFalse($run->throttled);
		$this->assertSame(2, $gate(2));
		$this->assertTrue($run->throttled);
	}//end testFetchAdmissionGateThrottlesAtTheCap()
}//end class
