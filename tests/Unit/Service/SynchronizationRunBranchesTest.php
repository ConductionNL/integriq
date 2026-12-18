<?php

/**
 * SynchronizationService: the small branches of a run.
 *
 * Follow-up chains, the contract embed, dead-letter capture, hash mapping,
 * extra-data fetching, the approval gate's change set, item screening, the
 * Tables deletion pass and the multipart file upload. Each was reached by the
 * suite only on its common path; these tests take the other ones.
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
use OCA\Integriq\Service\Helper\RegisterSave;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\Ownership\DisappearanceApplier;
use OCA\Integriq\Service\Ownership\DisappearancePolicy;
use OCA\Integriq\Service\Synchronization\ChangeSetBuilder;
use OCA\Integriq\Service\Synchronization\DeletionRun;
use OCA\Integriq\Service\Synchronization\ExternSyncRun;
use OCA\Integriq\Service\Synchronization\ItemRun;
use OCA\Integriq\Service\SyncItemDeadLetterService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Files\File;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * Branches of a run that the common path does not take.
 */
#[CoversClass(SynchronizationService::class)]
#[UsesClass(ChangeSetBuilder::class)]
#[UsesClass(DisappearanceApplier::class)]
#[UsesClass(DisappearancePolicy::class)]
#[UsesClass(RegisterSave::class)]
class SynchronizationRunBranchesTest extends TestCase {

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
	 * The mapping service double.
	 *
	 * @var MappingService&MockObject
	 */
	private $mappingService;

	/**
	 * Services the container hands out, keyed by id.
	 *
	 * @var array<string, mixed>
	 */
	private array $containerServices = [];

	/**
	 * The ids find() was asked for.
	 *
	 * @var array<int, string>
	 */
	private array $foundIds = [];

	/**
	 * Set up the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->mappingService = $this->createMock(MappingService::class);
		$this->resetChainStack();

	}//end setUp()

	/**
	 * Clear the static follow-up chain after each test.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		$this->resetChainStack();
		parent::tearDown();

	}//end tearDown()

	/**
	 * Empty the static chain stack.
	 *
	 * @param array<int, string> $stack The stack to set.
	 *
	 * @return void
	 */
	private function resetChainStack(array $stack = []): void {
		(new ReflectionClass(SynchronizationService::class))->setStaticPropertyValue('syncChainStack', $stack);

	}//end resetChainStack()

	/**
	 * The container double.
	 *
	 * @return ContainerInterface
	 */
	private function container(): ContainerInterface {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id) => ($this->containerServices[$id] ?? null)
		);

		return $container;

	}//end container()

	/**
	 * The constructor arguments.
	 *
	 * @return array<int, mixed>
	 */
	private function constructorArgs(): array {
		$callService = $this->createMock(CallService::class);
		$callService->method('applyConfigDot')->willReturnArgument(0);

		return [
			$callService,
			$this->mappingService,
			$this->container(),
			$this->orObjectService,
			$this->createMock(ObjectService::class),
			$this->logger,
			$this->createMock(SynchronizationLogService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class),
		];

	}//end constructorArgs()

	/**
	 * A real service.
	 *
	 * @return SynchronizationService
	 */
	private function service(): SynchronizationService {
		return new SynchronizationService(...$this->constructorArgs());

	}//end service()

	/**
	 * Call a private method.
	 *
	 * @param SynchronizationService $service The service.
	 * @param string                 $method  The method.
	 * @param array                  $args    Named arguments.
	 *
	 * @return mixed
	 */
	private function call(SynchronizationService $service, string $method, array $args): mixed {
		$reflection = new ReflectionMethod(SynchronizationService::class, $method);
		$reflection->setAccessible(true);

		return $reflection->invokeArgs($service, $args);

	}//end call()

	/**
	 * A follow-up already on the chain is skipped with a warning; the others run.
	 *
	 * @return void
	 */
	public function testFollowUpOnTheChainIsSkippedAndOthersRun(): void {
		$this->resetChainStack(['sync-a']);
		$this->orObjectService->method('find')->willReturnCallback(
			fn (...$args) => ObjectServiceMockBuilder::objectEntity($this, ['id' => (string)($args['id'] ?? $args[0])], (string)($args['id'] ?? $args[0]))
		);
		$this->logger->expects($this->once())->method('warning')->with($this->stringContains('Skipped follow-up synchronization "sync-a"'));

		$service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs($this->constructorArgs())
			->onlyMethods(['synchronize'])
			->getMock();
		$ran = [];
		$service->method('synchronize')->willReturnCallback(
			function ($synchronization, $isTest = false, $force = false) use (&$ran) {
				$ran[] = [$synchronization['id'] ?? null, $isTest, $force];
				return [];
			}
		);

		$run = new ExternSyncRun();
		$run->synchronization = ['followUps' => ['sync-a', 'sync-b']];
		$run->isTest = true;
		$run->force = false;

		$result = $this->call($service, 'runFollowUpChain', [$run]);

		$this->assertSame([1, ['sync-a']], $result);
		$this->assertSame([['sync-b', true, false]], $ran);

	}//end testFollowUpOnTheChainIsSkippedAndOthersRun()

	/**
	 * Past the embed cap the contracts are not inlined.
	 *
	 * @return void
	 */
	public function testEmbedIsSkippedPastTheCap(): void {
		$this->orObjectService->expects($this->never())->method('findAll');
		$this->logger->expects($this->once())->method('info')->with(
			$this->stringContains('Skipped _embed.contracts'),
			['count' => 3, 'cap' => 2]
		);

		$run = new ExternSyncRun();
		$run->sourceConfig = ['maxEmbeddedContracts' => 2];
		$run->result = ['contracts' => ['c1', 'c2', null, 'c3']];

		$this->call($this->service(), 'embedRunContracts', [$run]);

		$this->assertArrayNotHasKey('_embed', $run->result);

	}//end testEmbedIsSkippedPastTheCap()

	/**
	 * The embed stays aligned with `contracts`: null for a null id and for one that no longer resolves.
	 *
	 * @return void
	 */
	public function testEmbedIsPositionallyAligned(): void {
		$this->orObjectService->method('findAll')->willReturn(
			['results' => [ObjectServiceMockBuilder::objectEntity($this, ['originId' => 'o1'], 'c1')], 'total' => 1]
		);

		$run = new ExternSyncRun();
		$run->result = ['contracts' => ['c1', null, 'gone']];

		$this->call($this->service(), 'embedRunContracts', [$run]);

		$embed = $run->result['_embed']['contracts'];
		$this->assertCount(3, $embed);
		$this->assertSame('o1', $embed[0]['originId']);
		$this->assertNull($embed[1]);
		$this->assertNull($embed[2]);

	}//end testEmbedIsPositionallyAligned()

	/**
	 * A lookup failure yields no embedded contracts and a warning, not an exception.
	 *
	 * @return void
	 */
	public function testEmbedLookupFailureYieldsNulls(): void {
		$this->orObjectService->method('findAll')->willThrowException(new RuntimeException('db down'));
		$this->logger->expects($this->once())->method('warning')->with('Could not resolve contracts for _embed: db down');

		$run = new ExternSyncRun();
		$run->result = ['contracts' => ['c1']];

		$this->call($this->service(), 'embedRunContracts', [$run]);

		$this->assertSame([null], $run->result['_embed']['contracts']);

	}//end testEmbedLookupFailureYieldsNulls()

	/**
	 * A dead-letter write that fails is logged, never thrown.
	 *
	 * @return void
	 */
	public function testDeadLetterWriteFailureIsLogged(): void {
		$deadLetter = $this->createMock(SyncItemDeadLetterService::class);
		$deadLetter->expects($this->once())->method('recordFailure')->with(
			['uuid' => 'sync-dl'],
			['value' => 'scalar-item'],
			$this->stringStartsWith('RuntimeException: item broke ('),
			null
		)->willThrowException(new RuntimeException('table missing'));
		$this->containerServices[SyncItemDeadLetterService::class] = $deadLetter;
		$this->logger->expects($this->once())->method('warning')->with(
			'SynchronizationService: failed to persist sync_item_dead_letter entry.',
			['synchronizationId' => 'sync-dl', 'exception' => 'table missing']
		);

		$this->call($this->service(), 'captureSyncItemFailure', [['uuid' => 'sync-dl'], 'scalar-item', new RuntimeException('item broke')]);

	}//end testDeadLetterWriteFailureIsLogged()

	/**
	 * An array item's origin id is recorded with its failure.
	 *
	 * @return void
	 */
	public function testDeadLetterCarriesTheOriginId(): void {
		$deadLetter = $this->createMock(SyncItemDeadLetterService::class);
		$deadLetter->expects($this->once())->method('recordFailure')->with(
			['id' => 'sync-dl'],
			['id' => 42, 'name' => 'x'],
			// The reason names the class and the place, not only the message.
			$this->stringStartsWith('RuntimeException: item broke (SynchronizationRunBranchesTest.php:'),
			'42'
		)->willReturn(new ObjectEntity());
		$this->containerServices[SyncItemDeadLetterService::class] = $deadLetter;
		$this->logger->expects($this->never())->method('warning');

		$this->call($this->service(), 'captureSyncItemFailure', [['id' => 'sync-dl'], ['id' => 42, 'name' => 'x'], new RuntimeException('item broke')]);

	}//end testDeadLetterCarriesTheOriginId()

	/**
	 * A hash mapping that does not exist is handed back as an Exception.
	 *
	 * @return void
	 */
	public function testMissingHashMappingReturnsAnException(): void {
		$this->orObjectService->method('find')->willThrowException(new DoesNotExistException('no such mapping'));

		$result = $this->call($this->service(), 'mapHashObject', [['sourceHashMapping' => 'map-1'], ['a' => 1]]);

		$this->assertInstanceOf(Exception::class, $result);
		$this->assertSame('no such mapping', $result->getMessage());

	}//end testMissingHashMappingReturnsAnException()

	/**
	 * A hash mapping that exists is executed on the object.
	 *
	 * @return void
	 */
	public function testHashMappingIsExecuted(): void {
		$mapping = ObjectServiceMockBuilder::objectEntity($this, ['mapping' => []], 'map-1');
		$this->orObjectService->method('find')->willReturn($mapping);
		$this->mappingService->expects($this->once())->method('executeMapping')
			->with($mapping, ['a' => 1])
			->willReturn(['hashed' => 'yes']);

		$result = $this->call($this->service(), 'mapHashObject', [['sourceHashMapping' => 'map-1'], ['a' => 1]]);

		$this->assertSame(['hashed' => 'yes'], $result);

	}//end testHashMappingIsExecuted()

	/**
	 * Without a hash mapping a null find leaves the object as it is.
	 *
	 * @return void
	 */
	public function testHashMappingThatResolvesToNullKeepsTheObject(): void {
		$this->orObjectService->method('find')->willReturn(null);
		$this->mappingService->expects($this->never())->method('executeMapping');

		$result = $this->call($this->service(), 'mapHashObject', [['sourceHashMapping' => 'map-1'], ['a' => 1]]);

		$this->assertSame(['a' => 1], $result);

	}//end testHashMappingThatResolvesToNullKeepsTheObject()

	/**
	 * Each extra-data configuration is merged in turn; one without an endpoint changes nothing.
	 *
	 * @return void
	 */
	public function testExtraDataConfigWithoutEndpointKeepsTheObject(): void {
		$result = $this->call(
			$this->service(),
			'fetchMultipleExtraData',
			[['id' => 's'], [SynchronizationService::EXTRA_DATA_CONFIGS_LOCATION => [['keyToSetExtraData' => 'x']]], ['id' => 1, 'name' => 'n']]
		);

		$this->assertSame(['id' => 1, 'name' => 'n'], $result);

	}//end testExtraDataConfigWithoutEndpointKeepsTheObject()

	/**
	 * A non-array item is screened out as invalid, with a warning that previews it.
	 *
	 * @return void
	 */
	public function testNonArrayItemIsInvalidAndPreviewed(): void {
		$this->logger->expects($this->once())->method('warning')->with(
			'Synchronization item counted as invalid: source item is not an array',
			['synchronization' => 'Sync name', 'receivedType' => 'string', 'preview' => str_repeat('x', 200)]
		);

		$item = new ItemRun();
		$item->synchronization = ['name' => 'Sync name'];
		$object = str_repeat('x', 300);

		$reflection = new ReflectionMethod(SynchronizationService::class, 'screenItem');
		$reflection->setAccessible(true);
		$args = [$item, &$object];
		$result = $reflection->invokeArgs($this->service(), $args);

		$this->assertSame('invalid', $result);

	}//end testNonArrayItemIsInvalidAndPreviewed()

	/**
	 * A non-scalar, non-array item has no preview, and the uuid names the synchronization.
	 *
	 * @return void
	 */
	public function testNonScalarItemHasNoPreview(): void {
		$this->logger->expects($this->once())->method('warning')->with(
			$this->anything(),
			['synchronization' => 'u-1', 'receivedType' => 'null', 'preview' => '']
		);

		$this->call($this->service(), 'warnNonArrayItem', [['uuid' => 'u-1'], null]);

	}//end testNonScalarItemHasNoPreview()

	/**
	 * Extra data configured before conditions is fetched into the item before they are checked.
	 *
	 * @return void
	 */
	public function testExtraDataBeforeConditionsKeepsAnItemWithoutConditions(): void {
		$item = new ItemRun();
		$item->synchronization = ['id' => 's'];
		$item->sourceConfig = [
			SynchronizationService::EXTRA_DATA_BEFORE_CONDITIONS_LOCATION => 'true',
			SynchronizationService::EXTRA_DATA_CONFIGS_LOCATION => [[]],
		];
		$object = ['id' => 1];

		$reflection = new ReflectionMethod(SynchronizationService::class, 'screenItem');
		$reflection->setAccessible(true);
		$args = [$item, &$object];
		$result = $reflection->invokeArgs($this->service(), $args);

		$this->assertNull($result);
		$this->assertSame(['id' => 1], $object);

	}//end testExtraDataBeforeConditionsKeepsAnItemWithoutConditions()

	/**
	 * The gate's change set: mapped scalar items, unreadable items skipped, unreadable targets null.
	 *
	 * @return void
	 */
	public function testGateChangeSetMapsWrapsAndSkips(): void {
		$mapping = ObjectServiceMockBuilder::objectEntity($this, ['mapping' => []], 'map-1');
		$this->orObjectService->method('find')->willReturnCallback(
			function (...$args) use ($mapping) {
				$id = (string)($args['id'] ?? $args[0]);
				$this->foundIds[] = $id;
				if ($id === 'map-1') {
					return $mapping;
				}

				throw new RuntimeException('target unreadable');
			}
		);
		$this->orObjectService->method('findAll')->willReturn(
			['results' => [ObjectServiceMockBuilder::objectEntity($this, ['originId' => 'v2', 'targetId' => 't-2'], 'c-2')], 'total' => 1]
		);
		$this->mappingService->method('executeMapping')->willReturnCallback(
			fn ($mapping, array $input) => ['mappedValue' => $input['value']]
		);

		$synchronization = [
			'id' => 'sync-g',
			'targetId' => '1/2',
			'sourceTargetMapping' => 'map-1',
			'sourceConfig' => ['idPosition' => 'value'],
		];

		// 'v1' is a scalar item wrapped as {value}, the array without `value` cannot
		// give an origin id and is skipped.
		$changeSet = $this->call($this->service(), 'buildGateChangeSet', [$synchronization, ['v1', ['value' => 'v2'], ['other' => 1]], false]);

		// v1 is a scalar wrapped as {value} and has no contract; v2 has one, but its
		// target cannot be read, so it reads as a create as well.
		$this->assertSame(
			[['originId' => 'v1', 'fields' => ['mappedValue' => 'v1']], ['originId' => 'v2', 'fields' => ['mappedValue' => 'v2']]],
			$changeSet['created']
		);
		$this->assertSame(['map-1', 't-2'], $this->foundIds);
		$this->assertSame([], $changeSet['changed']);
		$this->assertSame([], $changeSet['removed']);

	}//end testGateChangeSetMapsWrapsAndSkips()

	/**
	 * A gate target that does not read back as an object is null.
	 *
	 * @return void
	 */
	public function testGateTargetThatIsNotAnObjectIsNull(): void {
		$this->orObjectService->method('find')->willReturn(null);

		$this->assertNull($this->call($this->service(), 'readGateTarget', [['targetId' => '1/2'], 't-1']));

	}//end testGateTargetThatIsNotAnObjectIsNull()

	/**
	 * An unknown disappearance policy refuses the whole deletion pass.
	 *
	 * @return void
	 */
	public function testUnknownPolicyRefusesTheDeletionPass(): void {
		$this->orObjectService->expects($this->never())->method('findAll');
		$guardInfo = null;

		$deleted = $this->service()->deleteInvalidObjects(
			['id' => 'sync-del', 'targetType' => 'register/schema', 'sourceConfig' => [DisappearancePolicy::CONFIG_KEY => 'vanish']],
			[],
			false,
			[],
			true,
			false,
			$guardInfo
		);

		$this->assertSame(0, $deleted);
		$this->assertTrue($guardInfo['guarded']);
		$this->assertSame('unknown_disappearance_policy', $guardInfo['reason']);
		$this->assertStringContainsString('"vanish"', $guardInfo['message']);

	}//end testUnknownPolicyRefusesTheDeletionPass()

	/**
	 * The Tables pass with a null kept list and a restriction deletes only rows named in the data.
	 *
	 * @return void
	 */
	public function testTableRowsAreDeletedOnlyWhenNamedUnderRestriction(): void {
		$this->orObjectService->method('findAll')->willReturn(
			[
				'results' => [
					ObjectServiceMockBuilder::objectEntity($this, ['originId' => 'src-1', 'targetId' => 'row-1'], 'c-1'),
					ObjectServiceMockBuilder::objectEntity($this, ['originId' => 'src-2', 'targetId' => 'row-2'], 'c-2'),
					ObjectServiceMockBuilder::objectEntity($this, ['originId' => 'src-3'], 'c-3'),
				],
				'total' => 3,
			]
		);
		$this->orObjectService->method('saveObject')->willReturnCallback(
			fn (...$args) => ObjectServiceMockBuilder::objectEntity($this, ($args['object'] ?? $args[0]), 'saved')
		);

		$service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs($this->constructorArgs())
			->onlyMethods(['updateTarget'])
			->getMock();
		$deletedTargets = [];
		$service->method('updateTarget')->willReturnCallback(
			function (array $contract, ?array $targetObject = [], ?string $action = 'save', ...$rest) use (&$deletedTargets) {
				$deletedTargets[] = [$contract['targetId'], $action];
				return $contract;
			}
		);

		$guardInfo = null;
		$deleted = $service->deleteInvalidObjects(
			['uuid' => 'sync-tab', 'targetType' => 'nextcloud-table'],
			null,
			true,
			['items' => [['id' => 'src-2']]],
			true,
			true,
			$guardInfo
		);

		$this->assertSame(1, $deleted);
		$this->assertSame([['row-2', 'delete']], $deletedTargets);

	}//end testTableRowsAreDeletedOnlyWhenNamedUnderRestriction()

	/**
	 * A contract seen again after being flagged absent has the flag cleared, with a log line.
	 *
	 * @return void
	 */
	public function testFinalizeContractClearsAnAbsenceFlag(): void {
		$this->logger->expects($this->once())->method('info')->with(
			'synchronizeContract: the source carries this record again, so its absence flag is cleared',
			['contractId' => 'c-abs']
		);
		$saved = [];
		$this->orObjectService->method('saveObject')->willReturnCallback(
			function (...$args) use (&$saved) {
				$saved[] = ($args['object'] ?? $args[0]);
				return ObjectServiceMockBuilder::objectEntity($this, ($args['object'] ?? $args[0]), 'c-abs');
			}
		);

		$this->call($this->service(), 'finalizeContract', [['uuid' => 'c-abs', 'absentAtSource' => true, 'endedAt' => '2026-01-01']]);

		$this->assertCount(1, $saved);
		$this->assertFalse($saved[0]['absentAtSource']);
		$this->assertNull($saved[0]['endedAt']);

	}//end testFinalizeContractClearsAnAbsenceFlag()

	/**
	 * A mock file.
	 *
	 * @param string $name    The name.
	 * @param string $content The content.
	 *
	 * @return File
	 */
	private function file(string $name, string $content): File {
		$file = $this->createMock(File::class);
		$file->method('getName')->willReturn($name);
		$file->method('getContent')->willReturn($content);
		$file->method('getMimeType')->willReturn('application/pdf');

		return $file;

	}//end file()

	/**
	 * Wire the file and object services the upload resolves through.
	 *
	 * @param FileService&MockObject $fileService The file service.
	 * @param string                 $expectedId  The object id the lookup must use.
	 *
	 * @return ObjectEntity The object the lookup returns.
	 */
	private function wireUpload($fileService, string $expectedId): ObjectEntity {
		$object = ObjectServiceMockBuilder::objectEntity($this, [], $expectedId);
		$objectService = $this->createMock(OrObjectService::class);
		$objectService->expects($this->once())->method('find')->with($expectedId)->willReturn($object);
		$this->containerServices['OCA\OpenRegister\Service\FileService'] = $fileService;
		$this->containerServices['OCA\OpenRegister\Service\ObjectService'] = $objectService;

		return $object;

	}//end wireUpload()

	/**
	 * A named file of the object resolved from the origin-id template is uploaded.
	 *
	 * @return void
	 */
	public function testUploadByFileNameFromOriginIdTemplate(): void {
		$fileService = $this->createMock(FileService::class);
		$object = $this->wireUpload($fileService, 'obj-origin-7');
		$fileService->expects($this->once())->method('getFile')->with($object, 'scan.pdf')->willReturn($this->file('scan.pdf', 'PDF'));

		$targetConfig = [
			'fileUpload' => ['objectId' => 'obj-{{ originId }}', 'fileName' => 'scan.pdf'],
			'json' => ['a' => 1],
			'headers' => ['Content-Type' => 'application/json', 'X-Keep' => 'y'],
		];
		$this->callUpload($targetConfig, ['originId' => 'origin-7']);

		$this->assertArrayNotHasKey('json', $targetConfig);
		$this->assertSame(['X-Keep' => 'y'], $targetConfig['headers']);
		$this->assertSame(
			[['name' => 'upload', 'contents' => 'PDF', 'filename' => 'scan.pdf', 'headers' => ['Content-Type' => 'application/pdf']]],
			$targetConfig['multipart']
		);

	}//end testUploadByFileNameFromOriginIdTemplate()

	/**
	 * `allFiles` uploads every file of the object, with the object's fields first.
	 *
	 * @return void
	 */
	public function testUploadAllFilesWithObjectFields(): void {
		$fileService = $this->createMock(FileService::class);
		$object = $this->wireUpload($fileService, 'origin-3');
		$fileService->expects($this->once())->method('getFiles')->with($object)
			->willReturn([$this->file('a.pdf', 'A'), $this->file('b.pdf', 'B')]);

		$targetConfig = [
			'fileUpload' => ['allFiles' => true, 'includeObject' => true, 'fieldName' => 'docs'],
			'json' => ['title' => 'T', 'meta' => ['k' => 'v']],
		];
		$this->callUpload($targetConfig, ['originId' => 'origin-3']);

		$names = array_map(fn (array $part): string => $part['name'] . '=' . ($part['filename'] ?? $part['contents']), $targetConfig['multipart']);
		$this->assertSame(['title=T', 'meta={"k":"v"}', 'docs=a.pdf', 'docs=b.pdf'], $names);

	}//end testUploadAllFilesWithObjectFields()

	/**
	 * A named file that does not exist leaves the JSON request as it was, with a warning.
	 *
	 * @return void
	 */
	public function testUploadWithoutAFileFallsBackToJson(): void {
		$fileService = $this->createMock(FileService::class);
		$this->wireUpload($fileService, 'origin-4');
		$fileService->method('getFile')->willReturn(null);
		$this->logger->expects($this->once())->method('warning')->with(
			'fileUpload configured but no file resolved; falling back to JSON payload',
			['synchronizationId' => 'sync-up', 'originId' => 'origin-4']
		);

		$targetConfig = ['fileUpload' => ['fileName' => 'missing.pdf'], 'json' => ['a' => 1]];
		$before = $targetConfig;
		$this->callUpload($targetConfig, ['originId' => 'origin-4', 'synchronizationId' => 'sync-up']);

		$this->assertSame($before, $targetConfig);

	}//end testUploadWithoutAFileFallsBackToJson()

	/**
	 * A file id that resolves to no node uploads nothing.
	 *
	 * @return void
	 */
	public function testUnknownFileIdResolvesNoFiles(): void {
		// The FileService stub carries no getFileById, so a plain double stands in.
		$fileService = new class {
			/**
			 * The ids looked up.
			 *
			 * @var list<int>
			 */
			public array $asked = [];

			/**
			 * No node has this id.
			 *
			 * @param int $id The node id.
			 *
			 * @return object|null
			 */
			public function getFileById(int $id): ?object {
				$this->asked[] = $id;
				return null;
			}
		};
		$this->containerServices['OCA\OpenRegister\Service\FileService'] = $fileService;

		$files = $this->call($this->service(), 'resolveUploadFiles', [['fileId' => '41'], ['originId' => 'origin-5']]);

		$this->assertSame([], $files);
		$this->assertSame([41], $fileService->asked);

	}//end testUnknownFileIdResolvesNoFiles()

	/**
	 * The default (first file) on an object without files uploads nothing.
	 *
	 * @return void
	 */
	public function testObjectWithoutFilesResolvesNoFiles(): void {
		$fileService = $this->createMock(FileService::class);
		$object = $this->wireUpload($fileService, 'origin-6');
		$fileService->expects($this->once())->method('getFiles')->with($object)->willReturn([]);

		$files = $this->call($this->service(), 'resolveUploadFiles', [[], ['originId' => 'origin-6']]);

		$this->assertSame([], $files);

	}//end testObjectWithoutFilesResolvesNoFiles()

	/**
	 * Run applyFileUploadToTargetConfig on a by-reference config.
	 *
	 * @param array $targetConfig The target config, updated in place.
	 * @param array $contract     The contract.
	 *
	 * @return void
	 */
	private function callUpload(array &$targetConfig, array $contract): void {
		$reflection = new ReflectionMethod(SynchronizationService::class, 'applyFileUploadToTargetConfig');
		$reflection->setAccessible(true);
		$args = [&$targetConfig, $contract];
		$reflection->invokeArgs($this->service(), $args);

	}//end callUpload()
}//end class
