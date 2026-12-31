<?php

/**
 * SynchronizationService: the legacy rule pipeline, rule by rule.
 *
 * `processRules()` resolves a synchronization's `actions`, orders them, skips
 * the ones whose timing or conditions do not match, and dispatches each to its
 * type handler. These tests drive that dispatch for every rule type the engine
 * offers, and the per-type handlers behind it.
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
use OCA\Integriq\Service\Helper\FlowToken;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\File\FileUpload;
use OCA\OpenRegister\Service\FileService;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\App\IAppManager;
use OCP\AppFramework\Http\JSONResponse;
use OCP\Files\File;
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
 * The rule pipeline and its per-type handlers.
 */
#[CoversClass(SynchronizationService::class)]
#[UsesClass(FlowToken::class)]
class SynchronizationServiceRulePipelineTest extends TestCase {

	/**
	 * The OpenRegister object service double (rules and synchronizations are read through it).
	 *
	 * @var OrObjectService&MockObject
	 */
	private $orObjectService;

	/**
	 * The mapping service double.
	 *
	 * @var MappingService&MockObject
	 */
	private $mappingService;

	/**
	 * The integriq object service double.
	 *
	 * @var ObjectService&MockObject
	 */
	private $objectService;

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
	 * Rule payloads the register holds, keyed by id.
	 *
	 * @var array<string, array>
	 */
	private array $rules = [];

	/**
	 * The service under test, with only synchronize() replaced.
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
		$this->mappingService = $this->createMock(MappingService::class);
		$this->objectService = $this->createMock(ObjectService::class);
		$this->logger = $this->createMock(LoggerInterface::class);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id) => ($this->containerServices[$id] ?? null)
		);

		// Rule reads resolve against $this->rules; an unknown id throws, which
		// getRuleById() turns into null.
		$this->orObjectService->method('find')->willReturnCallback(
			function ($id, $options = null) {
				if (isset($this->rules[$id]) === false) {
					throw new RuntimeException('no such object ' . $id);
				}

				return $this->entity(payload: $this->rules[$id]);
			}
		);

		$this->service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs(
				[
					$this->createMock(CallService::class),
					$this->mappingService,
					$container,
					$this->orObjectService,
					$this->objectService,
					$this->logger,
					$this->createMock(SynchronizationLogService::class),
					$this->createMock(IAppConfig::class),
					$this->createMock(SynchronizationApprovalGate::class),
				]
			)
			->onlyMethods(['synchronize'])
			->getMock();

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
	 * Invoke a private method of the service under test.
	 *
	 * @param string $name The method.
	 * @param array  $args Named arguments.
	 *
	 * @return mixed
	 */
	private function call(string $name, array $args): mixed {
		$method = (new ReflectionClass(SynchronizationService::class))->getMethod($name);

		return $method->invokeArgs($this->service, $args);

	}//end call()

	/**
	 * Run processRules() for a synchronization carrying the given rule ids.
	 *
	 * @param array          $ruleIds   The rule ids, in `actions` order.
	 * @param array          $data      The record.
	 * @param string         $timing    The phase.
	 * @param string|null    $objectId  The object id.
	 * @param FlowToken|null $flowToken The flow token.
	 *
	 * @return array|JSONResponse
	 */
	private function runRules(
		array $ruleIds,
		array $data,
		string $timing = 'before',
		?string $objectId = null,
		?FlowToken $flowToken = null,
	): array|JSONResponse {
		return $this->call(
			'processRules',
			[
				'synchronization' => ['name' => 'sync-a', 'actions' => $ruleIds],
				'data' => $data,
				'timing' => $timing,
				'objectId' => $objectId,
				'registerId' => 1,
				'schemaId' => 2,
				'flowToken' => $flowToken,
			]
		);

	}//end runRules()

	/**
	 * Rules run by `order`, not by their position in `actions`; a rule of the
	 * other timing, one whose conditions fail and an unresolvable id are skipped.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-ordered-rule-pipeline-transforms-running-data
	 */
	public function testRulesRunInOrderAndOnlyWhenTimingAndConditionsMatch(): void {
		$this->rules = [
			'second' => ['name' => 'second', 'type' => 'mapping', 'order' => 2, 'timing' => 'before', 'configuration' => ['mapping' => 'm2']],
			'first' => ['name' => 'first', 'type' => 'mapping', 'order' => 1, 'timing' => 'before', 'configuration' => ['mapping' => 'm1']],
			'after' => ['name' => 'after', 'type' => 'mapping', 'order' => 0, 'timing' => 'after', 'configuration' => ['mapping' => 'mx']],
			'gated' => [
				'name' => 'gated',
				'type' => 'mapping',
				'order' => 3,
				'timing' => 'before',
				'conditions' => ['==' => [['var' => 'kind'], 'other']],
				'configuration' => ['mapping' => 'mx'],
			],
			// Passes only while the flow token is injected into the data it sees.
			'tokened' => [
				'name' => 'tokened',
				'type' => 'mapping',
				'order' => 4,
				'timing' => 'before',
				'conditions' => ['!!' => [['var' => 'flowToken.syncInputOriginal.kind']]],
				'configuration' => ['mapping' => 'm4'],
			],
		];

		$mappedWith = [];
		$this->mappingService->method('getMapping')->willReturnCallback(
			function (string $id) use (&$mappedWith) {
				$mappedWith[] = $id;
				return new \OCA\OpenRegister\Db\Mapping();
			}
		);
		$this->mappingService->method('executeMapping')->willReturnCallback(
			function ($mapping, array $data) use (&$mappedWith): array {
				$this->assertArrayNotHasKey('flowToken', $data, 'The flow token is for conditions only, never for the handler.');
				$data['steps'][] = end($mappedWith);
				return $data;
			}
		);

		$result = $this->runRules(
			ruleIds: ['second', 'missing', 'after', 'first', 'gated', 'tokened'],
			data: ['kind' => 'zaak'],
			flowToken: new FlowToken(syncInputOriginal: ['kind' => 'zaak'])
		);

		$this->assertSame(['m1', 'm2', 'm4'], $mappedWith);
		$this->assertSame(['kind' => 'zaak', 'steps' => ['m1', 'm2', 'm4']], $result);

	}//end testRulesRunInOrderAndOnlyWhenTimingAndConditionsMatch()

	/**
	 * A synchronization without actions returns the data untouched, reading nothing.
	 *
	 * @return void
	 */
	public function testNoActionsReturnsTheDataUntouched(): void {
		$this->orObjectService->expects($this->never())->method('find');

		$this->assertSame(['a' => 1], $this->runRules(ruleIds: [], data: ['a' => 1]));

	}//end testNoActionsReturnsTheDataUntouched()

	/**
	 * An error rule short-circuits with its configured response; later rules do not run.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-error-rule-short-circuits-the-pipeline
	 */
	public function testAnErrorRuleShortCircuitsWithItsResponse(): void {
		$this->rules = [
			'err' => [
				'type' => 'error',
				'order' => 1,
				'timing' => 'before',
				'configuration' => ['error' => ['name' => 'Teapot', 'message' => 'short and stout', 'code' => 418]],
			],
			'map' => ['type' => 'mapping', 'order' => 2, 'timing' => 'before', 'configuration' => ['mapping' => 'm']],
		];
		$this->mappingService->expects($this->never())->method('executeMapping');

		$result = $this->runRules(ruleIds: ['err', 'map'], data: []);

		$this->assertInstanceOf(JSONResponse::class, $result);
		$this->assertSame(418, $result->getStatus());
		$this->assertSame(['error' => 'Teapot', 'message' => 'short and stout'], $result->getData());

	}//end testAnErrorRuleShortCircuitsWithItsResponse()

	/**
	 * An unknown rule type is refused as a 500, and logged, rather than skipped.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-unsupported-rule-type-fails-as-a-500
	 */
	public function testAnUnsupportedRuleTypeBecomesA500(): void {
		$this->rules = ['odd' => ['type' => 'telepathy', 'timing' => 'before']];
		$this->logger->expects($this->once())->method('error')
			->with($this->stringContains('Unsupported rule type: telepathy'));

		$result = $this->runRules(ruleIds: ['odd'], data: []);

		$this->assertInstanceOf(JSONResponse::class, $result);
		$this->assertSame(500, $result->getStatus());
		$this->assertSame(['error' => 'Rule processing failed: Unsupported rule type: telepathy'], $result->getData());

	}//end testAnUnsupportedRuleTypeBecomesA500()

	/**
	 * A synchronization rule runs the named synchronization and passes the record on unchanged.
	 *
	 * @return void
	 */
	public function testASyncRuleRunsTheNamedSynchronization(): void {
		$this->rules = [
			'chain' => [
				'type' => 'synchronization',
				'timing' => 'before',
				'configuration' => ['synchronization' => ['synchronization' => ' sync-b ', 'force' => 'true']],
			],
			'sync-b' => ['id' => 'sync-b', 'name' => 'B'],
		];

		$seen = null;
		$this->service->expects($this->once())->method('synchronize')->willReturnCallback(
			function ($synchronization, $isTest, $force) use (&$seen) {
				$seen = [$synchronization->jsonSerialize(), $isTest, $force];
				return [];
			}
		);

		$result = $this->runRules(ruleIds: ['chain'], data: ['x' => 'y']);

		$this->assertSame(['x' => 'y'], $result);
		$this->assertSame([['id' => 'sync-b', 'name' => 'B'], false, true], $seen);
		$this->assertSame([], (new ReflectionClass(SynchronizationService::class))->getStaticPropertyValue('syncChainStack'));

	}//end testASyncRuleRunsTheNamedSynchronization()

	/**
	 * A synchronization rule that names nothing is refused, not silently skipped.
	 *
	 * @return void
	 */
	public function testASyncRuleWithoutATargetIsRefused(): void {
		$this->rules = ['chain' => ['type' => 'synchronization', 'timing' => 'before', 'configuration' => []]];
		$this->service->expects($this->never())->method('synchronize');

		$result = $this->runRules(ruleIds: ['chain'], data: []);

		$this->assertInstanceOf(JSONResponse::class, $result);
		$this->assertStringContainsString('must name the synchronization to run', $result->getData()['error']);

	}//end testASyncRuleWithoutATargetIsRefused()

	/**
	 * A synchronization rule that would re-enter a running synchronization is refused,
	 * and the guard is unwound once the outer run returns.
	 *
	 * @return void
	 */
	public function testASyncRuleRefusesToReEnterARunningSynchronization(): void {
		$rule = ['type' => 'synchronization', 'configuration' => ['synchronization' => 'sync-b']];
		$this->rules = ['sync-b' => ['id' => 'sync-b']];

		$inner = null;
		$this->service->expects($this->once())->method('synchronize')->willReturnCallback(
			function () use ($rule, &$inner) {
				try {
					$this->call('processSyncRule', ['rule' => $rule, 'data' => []]);
				} catch (Exception $e) {
					$inner = $e->getMessage();
				}

				return [];
			}
		);

		$this->assertSame(['k' => 1], $this->call('processSyncRule', ['rule' => $rule, 'data' => ['k' => 1]]));
		$this->assertNotNull($inner);
		$this->assertStringContainsString('would re-enter synchronization "sync-b"', $inner);
		$this->assertSame([], (new ReflectionClass(SynchronizationService::class))->getStaticPropertyValue('syncChainStack'));

	}//end testASyncRuleRefusesToReEnterARunningSynchronization()

	/**
	 * A save_object rule maps the record, patches it onto the stored object and saves it.
	 *
	 * @return void
	 */
	public function testASaveObjectRuleMapsPatchesAndSaves(): void {
		$this->rules = [
			'save' => [
				'type' => 'save_object',
				'timing' => 'after',
				'configuration' => ['save_object' => ['register' => 'r', 'schema' => 's', 'mapping' => 'map-1', 'patch' => 'true']],
			],
		];

		$this->mappingService->expects($this->once())->method('getMapping')->with('map-1')
			->willReturn(new \OCA\OpenRegister\Db\Mapping());
		$this->mappingService->expects($this->once())->method('executeMapping')->willReturnCallback(
			function ($mapping, array $data): array {
				// The pre-mapping copy has been consumed before mapping.
				$this->assertSame(['title' => 'new'], $data);
				return ['title' => strtoupper($data['title'])];
			}
		);

		$stored = new class {
			/**
			 * The id the stored object was looked up by.
			 *
			 * @var string|null
			 */
			public ?string $askedFor = null;

			/**
			 * Return the stored object.
			 *
			 * @param mixed $id The id.
			 *
			 * @return object
			 */
			public function find($id): object {
				$this->askedFor = $id;
				return new class {
					/**
					 * The stored body.
					 *
					 * @return array
					 */
					public function getObject(): array {
						return ['title' => 'old', 'kept' => true];
					}

					/**
					 * The stored id.
					 *
					 * @return int
					 */
					public function getId(): int {
						return 7;
					}
				};
			}
		};
		$openRegisters = $this->createMock(OrObjectService::class);
		$openRegisters->method('getMapper')->with('objectEntity')->willReturn($stored);
		$this->objectService->method('getOpenRegisters')->willReturn($openRegisters);

		$saved = null;
		$this->orObjectService->expects($this->once())->method('saveObject')->willReturnCallback(
			function ($object, $options) use (&$saved) {
				$saved = [$object, $options->target->register, $options->target->schema];
				return $this->entity(payload: ['saved' => true]);
			}
		);

		$result = $this->runRules(
			ruleIds: ['save'],
			data: ['title' => 'new', '_objectBeforeMapping' => ['id' => 'obj-9']],
			timing: 'after'
		);

		$this->assertSame(['saved' => true], $result);
		$this->assertSame('obj-9', $stored->askedFor);
		$this->assertSame([['title' => 'NEW', 'kept' => true, 'id' => 7], 'r', 's'], $saved);

	}//end testASaveObjectRuleMapsPatchesAndSaves()

	/**
	 * Without a mapping or patch, a save_object rule saves the record as it is.
	 *
	 * @return void
	 */
	public function testASaveObjectRuleWithoutMappingSavesTheRecordAsIs(): void {
		$this->mappingService->expects($this->never())->method('getMapping');
		$this->objectService->expects($this->never())->method('getOpenRegisters');
		$this->orObjectService->expects($this->once())->method('saveObject')
			->with(['a' => 1])
			->willReturn($this->entity(payload: ['a' => 1, 'id' => 'u']));

		$result = $this->call(
			'processSaveObjectRule',
			['rule' => ['configuration' => ['save_object' => ['register' => 'r', 'schema' => 's']]], 'data' => ['a' => 1]]
		);

		$this->assertSame(['a' => 1, 'id' => 'u'], $result);

	}//end testASaveObjectRuleWithoutMappingSavesTheRecordAsIs()

	/**
	 * Wire the OpenRegister object and file services the write_file rule resolves.
	 *
	 * @param FileService&MockObject $fileService The file service double.
	 *
	 * @return ObjectEntity The object the files are saved on.
	 */
	private function wireFileServices(FileService $fileService): ObjectEntity {
		$objectEntity = new ObjectEntity();
		$registerObjects = $this->createMock(OrObjectService::class);
		$registerObjects->expects($this->once())->method('find')->with('obj-1')->willReturn($objectEntity);

		$this->containerServices['OCA\OpenRegister\Service\ObjectService'] = $registerObjects;
		$this->containerServices['OCA\OpenRegister\Service\FileService'] = $fileService;

		return $objectEntity;

	}//end wireFileServices()

	/**
	 * A saved-file double reporting the given path.
	 *
	 * @param string $path The path.
	 *
	 * @return File&MockObject
	 */
	private function file(string $path): File {
		$file = $this->createMock(File::class);
		$file->method('getPath')->willReturn($path);

		return $file;

	}//end file()

	/**
	 * A write_file rule saves one file under its configured name and tags, shared,
	 * and writes the saved path back into the record.
	 *
	 * @return void
	 */
	public function testAWriteFileRuleSavesASingleFileAndWritesItsPathBack(): void {
		$this->rules = [
			'write' => [
				'type' => 'write_file',
				'timing' => 'after',
				'configuration' => ['write_file' => ['filePath' => 'doc.body', 'fileNamePath' => 'doc.name', 'tags' => ['public']]],
			],
		];

		$fileService = $this->createMock(FileService::class);
		$objectEntity = $this->wireFileServices(fileService: $fileService);

		$fileService->expects($this->once())->method('saveFile')->willReturnCallback(
			function (ObjectEntity $on, FileUpload $upload) use ($objectEntity) {
				$this->assertSame($objectEntity, $on);
				$this->assertSame('report.pdf', $upload->fileName);
				$this->assertSame('%PDF', $upload->content);
				$this->assertTrue($upload->share);
				$this->assertSame(['public'], $upload->tags);
				return $this->file(path: '/files/report.pdf');
			}
		);

		$result = $this->runRules(
			ruleIds: ['write'],
			data: ['doc' => ['body' => '%PDF', 'name' => 'report.pdf']],
			timing: 'after',
			objectId: 'obj-1'
		);

		$this->assertSame(['doc' => ['body' => '/files/report.pdf', 'name' => 'report.pdf']], $result);

	}//end testAWriteFileRuleSavesASingleFileAndWritesItsPathBack()

	/**
	 * A single file that fails to save is logged and fails the rule, unshared when
	 * untagged (integriq#970: no longer a success with a null path).
	 *
	 * @return void
	 */
	public function testAWriteFileRuleFailsOnASingleFileThatFailsToSave(): void {
		$fileService = $this->createMock(FileService::class);
		$this->wireFileServices(fileService: $fileService);
		$fileService->method('saveFile')->willReturnCallback(
			function (ObjectEntity $on, FileUpload $upload) {
				$this->assertSame('default_file', $upload->fileName);
				$this->assertFalse($upload->share);
				throw new Exception('disk full');
			}
		);
		$this->logger->expects($this->once())->method('error')
			->with($this->stringContains('Failed to save file default_file: disk full'));
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('1 file(s) could not be saved on object obj-1: default_file');

		$this->call(
			'processWriteFileRule',
			[
				'rule' => ['configuration' => ['write_file' => ['filePath' => 'body', 'fileNamePath' => 'name']]],
				'data' => ['body' => 'abc'],
				'objectId' => 'obj-1',
				'registerId' => 1,
				'schemaId' => 2,
			]
		);

	}//end testAWriteFileRuleFailsOnASingleFileThatFailsToSave()

	/**
	 * A list of files is saved one by one: a labelled file gets its label as a tag
	 * when configured, a bare value gets a generated name, and one failure fails
	 * the rule after every file was tried, naming the file.
	 *
	 * @return void
	 */
	public function testAWriteFileRuleSavesAListOfFilesEachOnItsOwn(): void {
		$fileService = $this->createMock(FileService::class);
		$this->wireFileServices(fileService: $fileService);

		$uploads = [];
		$fileService->expects($this->exactly(3))->method('saveFile')->willReturnCallback(
			function (ObjectEntity $on, FileUpload $upload) use (&$uploads) {
				$uploads[] = [$upload->fileName, $upload->content, $upload->share, array_values($upload->tags)];
				if ($upload->fileName === 'file_2') {
					throw new Exception('rejected');
				}

				return $this->file(path: '/f/' . $upload->fileName);
			}
		);

		$failure = null;
		try {
			$this->call(
				'processWriteFileRule',
				[
					'rule' => ['configuration' => ['write_file' => ['filePath' => 'files', 'tags' => ['besluit']]]],
					'data' => [
						'files' => [
							['content' => 'A', 'filename' => 'a.txt', 'label' => 'besluit'],
							['content' => 'B', 'label' => 'other'],
							'C',
						],
					],
					'objectId' => 'obj-1',
					'registerId' => 1,
					'schemaId' => 2,
				]
			);
		} catch (Exception $exception) {
			$failure = $exception->getMessage();
		}

		$this->assertSame(
			[
				['a.txt', 'A', true, ['besluit']],
				['file_1', 'B', true, ['besluit']],
				['file_2', 'C', true, ['besluit']],
			],
			$uploads
		);
		$this->assertSame('1 file(s) could not be saved on object obj-1: file_2', $failure);

	}//end testAWriteFileRuleSavesAListOfFilesEachOnItsOwn()

	/**
	 * A write_file rule that runs before the object exists (no object id) is
	 * refused with a reason, not a TypeError.
	 *
	 * @return void
	 */
	public function testAWriteFileRuleBeforeTheObjectExistsIsRefused(): void {
		$this->containerServices['OCA\OpenRegister\Service\FileService'] = $this->createMock(FileService::class);
		$this->containerServices['OCA\OpenRegister\Service\FileService']->expects($this->never())->method('saveFile');
		$this->expectException(Exception::class);
		$this->expectExceptionMessage('cannot run before the object is saved');

		$this->call(
			'processWriteFileRule',
			[
				'rule' => ['configuration' => ['write_file' => ['filePath' => 'body']]],
				'data' => ['body' => 'abc'],
				'objectId' => null,
				'registerId' => null,
				'schemaId' => null,
			]
		);

	}//end testAWriteFileRuleBeforeTheObjectExistsIsRefused()

	/**
	 * Without files at the configured path nothing is resolved or saved.
	 *
	 * @return void
	 */
	public function testAWriteFileRuleWithNoFilesReturnsTheRecord(): void {
		$this->containerServices['OCA\OpenRegister\Service\FileService'] = $this->createMock(FileService::class);
		$this->containerServices['OCA\OpenRegister\Service\FileService']->expects($this->never())->method('saveFile');

		$result = $this->call(
			'processWriteFileRule',
			[
				'rule' => ['configuration' => ['write_file' => ['filePath' => 'files']]],
				'data' => ['files' => [], 'other' => 1],
				'objectId' => 'obj-1',
				'registerId' => 1,
				'schemaId' => 2,
			]
		);

		$this->assertSame(['files' => [], 'other' => 1], $result);

	}//end testAWriteFileRuleWithNoFilesReturnsTheRecord()

	/**
	 * A write_file rule without its configuration block is refused.
	 *
	 * @return void
	 */
	public function testAWriteFileRuleWithoutConfigurationIsRefused(): void {
		$this->rules = ['write' => ['type' => 'write_file', 'timing' => 'after', 'configuration' => []]];

		$result = $this->runRules(ruleIds: ['write'], data: [], timing: 'after', objectId: 'obj-1');

		$this->assertInstanceOf(JSONResponse::class, $result);
		$this->assertSame(['error' => 'Rule processing failed: No configuration found for write_file'], $result->getData());

	}//end testAWriteFileRuleWithoutConfigurationIsRefused()

	/**
	 * A fetch_file rule's success line carries the tally, and a rule that saved
	 * nothing while files failed is warned about.
	 *
	 * @return void
	 */
	public function testAFetchFileRuleReportsItsTallyAndWarnsWhenNothingArrived(): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->with('openregister')->willReturn(true);
		$this->containerServices[IAppManager::class] = $appManager;

		$this->rules = [
			'fetch' => [
				'name' => 'fetch-docs',
				'type' => 'fetch_file',
				'timing' => 'after',
				'configuration' => ['fetch_file' => ['filePath' => 'nowhere']],
			],
		];

		// Two failures and nothing saved, as a previous fetch pass would leave it.
		$reflection = new ReflectionClass(SynchronizationService::class);
		$reflection->getProperty('fileFetchFailed')->setValue($this->service, 2);
		$reflection->getProperty('fileFetchSkipped')->setValue($this->service, 1);

		$this->logger->expects($this->once())->method('warning')
			->with($this->stringContains('Rule fetch-docs of type fetch_file saved NO files (2 failed) for synchronization sync-a'));
		$infos = [];
		$this->logger->method('info')->willReturnCallback(
			function (string $message) use (&$infos) {
				$infos[] = $message;
			}
		);

		$this->assertSame(['a' => 1], $this->runRules(ruleIds: ['fetch'], data: ['a' => 1], timing: 'after'));
		$this->assertStringEndsWith(' — files saved: 0, failed: 2, skipped: 1', end($infos));

		// The tally is consumed: a second report starts from zero.
		$this->assertSame(
			' — files saved: 0, failed: 0, skipped: 0',
			$this->call('fetchFileRuleOutcome', ['rule' => ['type' => 'fetch_file'], 'synchronization' => []])
		);

	}//end testAFetchFileRuleReportsItsTallyAndWarnsWhenNothingArrived()

	/**
	 * runFetchFileRule() refuses a missing rule and a rule of another type, and
	 * delegates a fetch_file rule.
	 *
	 * @return void
	 */
	public function testRunFetchFileRuleChecksTheRuleBeforeDelegating(): void {
		$appManager = $this->createMock(IAppManager::class);
		$appManager->method('isEnabledForUser')->willReturn(true);
		$this->containerServices[IAppManager::class] = $appManager;

		$this->rules = [
			'map' => ['type' => 'mapping'],
			'fetch' => ['type' => ' fetch_file ', 'configuration' => ['fetch_file' => ['endpoint' => null]]],
		];

		try {
			$this->service->runFetchFileRule(ruleId: 'gone', data: []);
			$this->fail('A missing rule must be refused.');
		} catch (Exception $e) {
			$this->assertSame('fetch_file rule "gone" was not found.', $e->getMessage());
		}

		try {
			$this->service->runFetchFileRule(ruleId: 'map', data: []);
			$this->fail('A rule of another type must be refused.');
		} catch (Exception $e) {
			$this->assertSame('Rule "map" is of type "mapping", not fetch_file.', $e->getMessage());
		}

		$this->assertSame(['d' => 1], $this->service->runFetchFileRule(ruleId: 'fetch', data: ['d' => 1]));

	}//end testRunFetchFileRuleChecksTheRuleBeforeDelegating()

}//end class
