<?php

/**
 * Unit tests for SoftwareCatalogueService.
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
 * @spec openspec/specs/software-catalogus-events/spec.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use Exception;
use OCA\Integriq\Service\SoftwareCatalogueService;
use OCA\Integriq\Service\SourceMappingService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Db\Schema;
use OCA\OpenRegister\Db\SchemaMapper;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use React\Promise\PromiseInterface;
use RuntimeException;
use Throwable;
use TypeError;

/**
 * GIVEN a GEMMA model and its views WHEN the service extends them THEN every
 * node and connection carries the `-sc` suffix and its element or relationship,
 * and the extended view is saved over the earlier one.
 */
#[CoversClass(SoftwareCatalogueService::class)]
class SoftwareCatalogueServiceTest extends TestCase {

	/**
	 * The logger.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private LoggerInterface&MockObject $logger;

	/**
	 * Hands out the OpenRegister object service.
	 *
	 * @var SourceMappingService&MockObject
	 */
	private SourceMappingService&MockObject $sourceMapping;

	/**
	 * Finds the `extendview` schema.
	 *
	 * @var SchemaMapper&MockObject
	 */
	private SchemaMapper&MockObject $schemaMapper;

	/**
	 * The `extendview` schema.
	 *
	 * @var Schema
	 */
	private Schema $extendViewSchema;

	/**
	 * The recording object service double.
	 *
	 * @var ObjectService
	 */
	private ObjectService $openRegister;

	/**
	 * Fresh doubles per test.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->logger        = $this->createMock(LoggerInterface::class);
		$this->sourceMapping = $this->createMock(SourceMappingService::class);
		$this->schemaMapper  = $this->createMock(SchemaMapper::class);

		$this->extendViewSchema = new class extends Schema {
			/**
			 * The schema id.
			 *
			 * @return integer
			 */
			public function getId(): int {
				return 7;
			}
		};
		$this->schemaMapper->method('find')->with('extendview')->willReturn($this->extendViewSchema);

		// OpenRegister's setRegister()/setSchema() accept an entity, an id or a slug;
		// the stub only declares string, so widen them here to record what is passed.
		$this->openRegister = new class extends ObjectService {
			/** @var ObjectEntity|null */
			public ?ObjectEntity $model = null;
			/** @var array<int, mixed> */
			public array $existing = [];
			/** @var Throwable|null */
			public ?Throwable $saveThrows = null;
			/** @var list<array<int, mixed>> */
			public array $calls = [];

			public function find($id, ?ObjectFindOptions $options = null, bool $_rbac = true, bool $_multitenancy = true): ?ObjectEntity {
				$this->calls[] = ['find', $id, $options?->register, $options?->schema];
				return $this->model;
			}

			public function findAll(array $config = [], bool $_rbac = true, bool $_multitenancy = true): array {
				$this->calls[] = ['findAll', $config];
				return $this->existing;
			}

			public function setRegister(mixed $register): static {
				$this->calls[] = ['setRegister', $register];
				return $this;
			}

			public function setSchema(mixed $schema): static {
				$this->calls[] = ['setSchema', $schema];
				return $this;
			}

			public function saveObject($object, ObjectSaveOptions $options = new ObjectSaveOptions(), bool $_rbac = true, bool $_multitenancy = true): ObjectEntity {
				$this->calls[] = ['saveObject', $object, $options->uuid];
				if ($this->saveThrows !== null) {
					throw $this->saveThrows;
				}

				return new ObjectEntity();
			}

			/**
			 * The calls of one method.
			 *
			 * @param string $method The method name.
			 *
			 * @return list<array<int, mixed>>
			 */
			public function callsTo(string $method): array {
				return array_values(array_filter($this->calls, fn (array $call): bool => $call[0] === $method));
			}
		};
	}//end setUp()

	/**
	 * The service, with OpenRegister present or absent and the configured suffix.
	 *
	 * @param bool   $withOpenRegister Whether getOpenRegisters() answers.
	 * @param string $suffix           The admin-configured suffix.
	 *
	 * @return SoftwareCatalogueService
	 */
	private function service(bool $withOpenRegister = true, string $suffix = '-sc'): SoftwareCatalogueService {
		$this->sourceMapping->method('getOpenRegisters')->willReturn($withOpenRegister === true ? $this->openRegister : null);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->expects($this->once())
			->method('getValueString')
			->with('integriq', 'software_catalogue.suffix', '-sc')
			->willReturn($suffix);

		return new SoftwareCatalogueService(
			logger: $this->logger,
			objectService: $this->sourceMapping,
			schemaMapper: $this->schemaMapper,
			appConfig: $appConfig
		);
	}//end service()

	/**
	 * A GEMMA model with two elements and two relationships.
	 *
	 * @return array<string, mixed>
	 */
	private function model(): array {
		return [
			'id'            => 'model-1',
			'elements'      => [
				['identifier' => 'el-a', 'name' => 'Zaaksysteem'],
				['identifier' => 'el-b', 'name' => 'DMS'],
			],
			'relationships' => [
				['identifier' => 'rel-ab', 'source' => 'el-a', 'target' => 'el-b'],
				['identifier' => 'rel-xy', 'source' => 'x', 'target' => 'y'],
			],
		];
	}//end model()

	/**
	 * A view whose nodes and connections exercise every extension path.
	 *
	 * @param string $identifier The view identifier.
	 *
	 * @return array<string, mixed>
	 */
	private function view(string $identifier = 'view-1'): array {
		return [
			'@self'       => ['id' => 'self-id'],
			'id'          => 'view-id',
			'identifier'  => $identifier,
			'nodes'       => [
				[
					'identifier' => 'n1',
					'type'       => 'Element',
					'elementRef' => 'el-a',
					'nodes'      => [
						['identifier' => 'n2-sc', 'type' => 'Element', 'elementRef' => 'el-b'],
					],
				],
				['identifier' => 'n3', 'type' => 'Element', 'elementRef' => 'el-b'],
				['identifier' => 'n4', 'type' => 'Label'],
			],
			'connections' => [
				['identifier' => 'c1', 'type' => 'Relationship', 'relationshipRef' => 'rel-ab', 'source' => 'n1', 'target' => 'n3-sc'],
				['identifier' => 'c2-sc', 'type' => 'Relationship', 'source' => 'n1', 'target' => 'n4'],
			],
		];
	}//end view()

	/**
	 * The settled state of a promise.
	 *
	 * @param PromiseInterface $promise The promise.
	 *
	 * @return array{0: string, 1: mixed}
	 */
	private function settle(PromiseInterface $promise): array {
		$state = ['pending', null];
		$promise->then(
			function ($value) use (&$state): void {
				$state = ['fulfilled', $value];
			},
			function ($reason) use (&$state): void {
				$state = ['rejected', $reason];
			}
		);
		return $state;
	}//end settle()

	/**
	 * Without OpenRegister extendView rejects and touches nothing.
	 *
	 * @return void
	 */
	public function testExtendViewRejectsWithoutOpenRegister(): void {
		$this->schemaMapper->expects($this->never())->method('find');

		[$state, $reason] = $this->settle($this->service(withOpenRegister: false)->extendView($this->view(), $this->model()));

		$this->assertSame('rejected', $state);
		$this->assertInstanceOf(Exception::class, $reason);
		$this->assertSame('OpenRegister service is not available', $reason->getMessage());
	}//end testExtendViewRejectsWithoutOpenRegister()

	/**
	 * Without OpenRegister extendModel rejects and touches nothing.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md#scenario-or-unavailable-rejects-the-promise
	 */
	public function testExtendModelRejectsWithoutOpenRegister(): void {
		$this->schemaMapper->expects($this->never())->method('find');

		[$state, $reason] = $this->settle($this->service(withOpenRegister: false)->extendModel('model-1'));

		$this->assertSame('rejected', $state);
		$this->assertSame('OpenRegister service is not available', $reason->getMessage());
	}//end testExtendModelRejectsWithoutOpenRegister()

	/**
	 * extendView suffixes and enriches nodes (nested too) and connections, then saves.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md#scenario-extendnode-attaches-a-matching-element
	 */
	public function testExtendViewSavesTheExtendedView(): void {
		$this->logger->expects($this->exactly(2))
			->method('warning')
			->with('No matching element found for node', $this->anything());

		$this->service()->extendView($this->view(), $this->model());

		$this->assertSame([['setSchema', $this->extendViewSchema]], $this->openRegister->callsTo('setSchema'));
		$saves = $this->openRegister->callsTo('saveObject');
		$this->assertCount(1, $saves);
		[, $saved, $uuid] = $saves[0];
		$this->assertNull($uuid);

		$elA = ['identifier' => 'el-a', 'name' => 'Zaaksysteem'];
		$elB = ['identifier' => 'el-b', 'name' => 'DMS'];
		$this->assertSame(
			[
				'identifier'  => 'view-1',
				'nodes'       => [
					[
						'identifier' => 'n1-sc',
						'type'       => 'Element',
						'elementRef' => 'el-a',
						'nodes'      => [
							['identifier' => 'n2-sc', 'type' => 'Element', 'elementRef' => 'el-b', 'element' => $elB],
						],
						'element'    => $elA,
					],
					['identifier' => 'n3-sc', 'type' => 'Element', 'elementRef' => 'el-b', 'element' => $elB],
					['identifier' => 'n4-sc', 'type' => 'Label'],
				],
				'connections' => [
					[
						'identifier'      => 'c1-sc',
						'type'            => 'Relationship',
						'relationshipRef' => 'rel-ab',
						'source'          => 'n1-sc',
						'target'          => 'n3-sc',
						'relationship'    => ['identifier' => 'rel-ab', 'source' => 'el-a', 'target' => 'el-b'],
					],
					['identifier' => 'c2-sc', 'type' => 'Relationship', 'source' => 'n1', 'target' => 'n4'],
				],
				'model'       => 'model-1',
			],
			$saved
		);
	}//end testExtendViewSavesTheExtendedView()

	/**
	 * The configured suffix is used, and the model id falls back to `@self.id`.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md#scenario-extendconnection-appends-suffix-to-sourcetarget
	 */
	public function testExtendViewUsesConfiguredSuffixAndSelfModelId(): void {
		$model = $this->model();
		unset($model['id']);
		$model['@self'] = ['id' => 'model-self'];
		$view = [
			'identifier'  => 'v',
			'nodes'       => [['identifier' => 'n1', 'type' => 'Element', 'elementRef' => 'el-a']],
			'connections' => [['identifier' => 'c1', 'type' => 'Relationship', 'relationshipRef' => 'rel-ab', 'source' => 'n1-x', 'target' => 'n2']],
		];

		$this->service(suffix: '-x')->extendView($view, $model);

		[, $saved] = $this->openRegister->callsTo('saveObject')[0];
		$this->assertSame('model-self', $saved['model']);
		$this->assertSame('n1-x', $saved['nodes'][0]['identifier']);
		$this->assertSame(['c1-x', 'n1-x', 'n2-x'], [$saved['connections'][0]['identifier'], $saved['connections'][0]['source'], $saved['connections'][0]['target']]);
	}//end testExtendViewUsesConfiguredSuffixAndSelfModelId()

	/**
	 * A reference to an unknown element or relationship is suffixed and warned about, not enriched.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md#scenario-findelementfornode-misses-cleanly
	 */
	public function testUnknownReferencesAreLeftUnextended(): void {
		$warned = [];
		$this->logger->method('warning')->willReturnCallback(
			function (string $message, array $context) use (&$warned): void {
				$warned[] = $context['node']['identifier'];
			}
		);
		$view = [
			'identifier'  => 'v',
			'nodes'       => [['identifier' => 'n1', 'type' => 'Element', 'elementRef' => 'el-missing']],
			'connections' => [['identifier' => 'c1', 'type' => 'Relationship', 'relationshipRef' => 'rel-missing', 'source' => 'a', 'target' => 'b']],
		];

		$this->service()->extendView($view, $this->model());

		[, $saved] = $this->openRegister->callsTo('saveObject')[0];
		$this->assertSame(['n1-sc', 'c1-sc'], $warned);
		$this->assertSame([['identifier' => 'n1-sc', 'type' => 'Element', 'elementRef' => 'el-missing']], $saved['nodes']);
		$this->assertSame(
			[['identifier' => 'c1-sc', 'type' => 'Relationship', 'relationshipRef' => 'rel-missing', 'source' => 'a', 'target' => 'b']],
			$saved['connections']
		);
	}//end testUnknownReferencesAreLeftUnextended()

	/**
	 * A failing node is logged and rejects the view; nothing is saved.
	 *
	 * @return void
	 */
	public function testFailingNodeRejectsTheView(): void {
		$boom = new RuntimeException('boom');
		$this->logger->method('warning')->willThrowException($boom);
		$this->logger->expects($this->once())
			->method('error')
			->with('Failed to extend node: boom', $this->callback(fn (array $ctx): bool => $ctx['exception'] === $boom && $ctx['node']['identifier'] === 'n4-sc'));

		$view = $this->view();
		$view['connections'] = [];
		$view['nodes'] = [['identifier' => 'n4', 'type' => 'Label']];
		[$state, $reason] = $this->settle($this->service()->extendView($view, $this->model()));

		$this->assertSame(['rejected', $boom], [$state, $reason]);
		$this->assertSame([], $this->openRegister->callsTo('saveObject'));
	}//end testFailingNodeRejectsTheView()

	/**
	 * A failing nested node rejects its parent, and so the view.
	 *
	 * @return void
	 */
	public function testFailingNestedNodeRejectsTheView(): void {
		$boom = new RuntimeException('nested');
		$this->logger->method('warning')->willThrowException($boom);

		$view = $this->view();
		$view['connections'] = [];
		$view['nodes'] = [
			[
				'identifier' => 'n1',
				'type'       => 'Element',
				'elementRef' => 'el-a',
				'nodes'      => [['identifier' => 'n9', 'type' => 'Label']],
			],
		];
		[$state, $reason] = $this->settle($this->service()->extendView($view, $this->model()));

		$this->assertSame(['rejected', $boom], [$state, $reason]);
		$this->assertSame([], $this->openRegister->callsTo('saveObject'));
	}//end testFailingNestedNodeRejectsTheView()

	/**
	 * A failing connection is logged and rejects the view.
	 *
	 * @return void
	 */
	public function testFailingConnectionRejectsTheView(): void {
		$boom = new RuntimeException('conn');
		$this->logger->method('warning')->willThrowException($boom);
		$this->logger->expects($this->once())
			->method('error')
			->with('Failed to extend node: conn', $this->callback(fn (array $ctx): bool => $ctx['node']['identifier'] === 'c2-sc'));

		$view = $this->view();
		$view['nodes'] = [];
		$view['connections'] = [['identifier' => 'c2', 'type' => 'Relationship', 'source' => 'a', 'target' => 'b']];
		[$state, $reason] = $this->settle($this->service()->extendView($view, $this->model()));

		$this->assertSame(['rejected', $boom], [$state, $reason]);
		$this->assertSame([], $this->openRegister->callsTo('saveObject'));
	}//end testFailingConnectionRejectsTheView()

	/**
	 * A failing save rejects the view.
	 *
	 * @return void
	 */
	public function testFailingSaveRejectsTheView(): void {
		$this->openRegister->saveThrows = new RuntimeException('save failed');

		[$state, $reason] = $this->settle($this->service()->extendView($this->view(), $this->model()));

		$this->assertSame(['rejected', $this->openRegister->saveThrows], [$state, $reason]);
	}//end testFailingSaveRejectsTheView()

	/**
	 * A node that is not an array fails the processing step and rejects the view.
	 *
	 * @return void
	 */
	public function testMalformedNodeRejectsTheView(): void {
		$view = $this->view();
		$view['nodes'] = ['not-a-node'];

		[$state, $reason] = $this->settle($this->service()->extendView($view, $this->model()));

		$this->assertSame('rejected', $state);
		$this->assertInstanceOf(TypeError::class, $reason);
		$this->assertSame([], $this->openRegister->callsTo('saveObject'));
	}//end testMalformedNodeRejectsTheView()

	/**
	 * extendModel loads the model, scopes to its register and the extendview schema,
	 * and saves every view, over the earlier extension when one exists.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md#scenario-extendmodel-walks-all-views
	 */
	public function testExtendModelExtendsEveryViewOverTheEarlierOne(): void {
		$model = $this->model();
		$model['views'] = [$this->view('view-1'), $this->view('view-2')];

		$modelEntity = $this->createMock(ObjectEntity::class);
		$modelEntity->method('jsonSerialize')->willReturn($model);
		$modelEntity->method('getRegister')->willReturn('5');
		$this->openRegister->model = $modelEntity;

		$earlier = $this->createMock(ObjectEntity::class);
		$earlier->method('jsonSerialize')->willReturn(['identifier' => 'view-2']);
		$earlier->method('getUuid')->willReturn('uuid-earlier');
		$other = $this->createMock(ObjectEntity::class);
		$other->method('jsonSerialize')->willReturn(['identifier' => 'view-9']);
		$other->method('getUuid')->willReturn('uuid-other');
		$this->openRegister->existing = [$other, $earlier];

		$this->service()->extendModel('model-1');

		$this->assertSame(['find', 'model-1', 'vng-gemma', 'model'], $this->openRegister->calls[0]);
		$this->assertSame([['setRegister', '5']], $this->openRegister->callsTo('setRegister'));
		$this->assertSame(
			[['findAll', ['filters' => ['register' => '5', 'schema' => 7]]]],
			$this->openRegister->callsTo('findAll')
		);

		$saves = $this->openRegister->callsTo('saveObject');
		$this->assertCount(2, $saves);
		$this->assertSame(['view-1', null], [$saves[0][1]['identifier'], $saves[0][2]]);
		$this->assertSame(['view-2', 'uuid-earlier'], [$saves[1][1]['identifier'], $saves[1][2]]);
		$this->assertSame('model-1', $saves[1][1]['model']);
	}//end testExtendModelExtendsEveryViewOverTheEarlierOne()

	/**
	 * An element's relations are the ones naming it as source or as target, and no others.
	 *
	 * The helper is private and its result is not attached to a node, so it is read through reflection.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/software-catalogus-events/spec.md#scenario-findrelationsforelement-returns-matches
	 */
	public function testAnElementsRelationsAreThoseNamingItAsSourceOrTarget(): void {
		$service   = $this->service();
		$relations = [
			['identifier' => 'r1', 'source' => 'e1', 'target' => 'x'],
			['identifier' => 'r2', 'source' => 'y', 'target' => 'e1'],
			['identifier' => 'r3', 'source' => 'e2', 'target' => 'z'],
		];

		$property = new \ReflectionProperty(SoftwareCatalogueService::class, 'relations');
		$property->setValue($service, $relations);
		$method = new \ReflectionMethod(SoftwareCatalogueService::class, 'findRelationsForElement');

		$this->assertSame(expected: [$relations[0], $relations[1]], actual: $method->invoke($service, ['identifier' => 'e1']));
		$this->assertSame(expected: [$relations[2]], actual: $method->invoke($service, ['identifier' => 'e2']));
		$this->assertSame(expected: [], actual: $method->invoke($service, ['identifier' => 'e3']));
	}//end testAnElementsRelationsAreThoseNamingItAsSourceOrTarget()

}//end class
