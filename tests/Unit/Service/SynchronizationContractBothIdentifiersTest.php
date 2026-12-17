<?php

/**
 * Unit tests for a synchronization whose contracts are stored under its uuid and its slug (REQ-027).
 *
 * The engine, the flow contract step and the deletion pass all run for real over
 * one in-memory contract store. Only the target write (updateTarget) is replaced.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Event\SynchronizationDeletionGuardedEvent;
use OCA\Integriq\Flow\ContractMatchNode;
use OCA\Integriq\Flow\FlowOwner;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationContractKeys;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IAppConfig;
use OCP\IL10N;
use OCP\ISession;
use OCP\IURLGenerator;
use OCP\IUser;
use OCP\IUserManager;
use OCP\IUserSession;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

/**
 * The engine stores contracts under the uuid, the flow under the slug.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-contracts-are-found-under-every-identifier-of-their-synchronization-req-027
 */
class SynchronizationContractBothIdentifiersTest extends TestCase {

	private const SYNC_ID = 'sync-both-identifiers';
	private const SLUG = 'both-identifiers';

	/**
	 * @var SynchronizationService&MockObject
	 */
	private $service;

	/**
	 * @var CallService&MockObject
	 */
	private $callService;

	/**
	 * @var ORObjectService&MockObject
	 */
	private $orObjectService;

	private SynchronizationContractService $contracts;

	/**
	 * Contract rows in storage order: uuid => payload.
	 *
	 * @var array<string, array>
	 */
	private array $contractStore = [];

	/**
	 * The uuids of the target objects that exist.
	 *
	 * @var string[]
	 */
	private array $targets = [];

	/**
	 * The schema an existing target is in when it is not the synchronization's own.
	 *
	 * @var array<string, string>
	 */
	private array $targetSchemas = [];

	/**
	 * The target OpenRegister deletes along with another one: deleted uuid => uuid that goes with it.
	 *
	 * @var array<string, string>
	 */
	private array $cascades = [];

	/**
	 * Target uuids whose lookup fails.
	 *
	 * @var string[]
	 */
	private array $unreadableTargets = [];

	/**
	 * Whether contract lookups miss the contracts stored under the slug.
	 *
	 * @var bool
	 */
	private bool $slugContractsHidden = false;

	/**
	 * Whether contract lookups return the contracts of every synchronization.
	 *
	 * @var bool
	 */
	private bool $synchronizationFilterIgnored = false;

	/**
	 * The target uuids that were marked as gone from the source, in order.
	 *
	 * @var string[]
	 */
	private array $absentTargets = [];

	/**
	 * The mapping service; it maps an item to itself unless its id is in $unmappable.
	 *
	 * @var MappingService&MockObject
	 */
	private $mappingService;

	/**
	 * The source ids whose mapping throws.
	 *
	 * @var string[]
	 */
	private array $unmappable = [];

	/**
	 * Every report that the ratio guard tripped: `log` or `event`.
	 *
	 * @var string[]
	 */
	private array $guardReports = [];

	/**
	 * Whether writing item N also writes a sub-object that has origin id N + 1.
	 *
	 * @var bool
	 */
	private bool $withSubObjects = false;

	/**
	 * Source configuration the synchronization has for every run.
	 *
	 * @var array
	 */
	private array $extraSourceConfig = [];

	/**
	 * Where a write fails: `claim`, `target` or nowhere. The slug contracts are found again after it.
	 *
	 * @var string
	 */
	private string $failAt = '';

	/**
	 * How many source pages the engine fetched.
	 *
	 * @var int
	 */
	private int $fetchedPages = 0;

	/**
	 * Build the store-backed OpenRegister mock and the service.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$orObjectService = $this->storeBackedObjectService();
		$this->orObjectService = $orObjectService;
		$this->callService = $this->createMock(CallService::class);
		$this->callService->method('applyConfigDot')->willReturnArgument(0);
		$this->contracts = new SynchronizationContractService(
			$orObjectService,
			new SynchronizationContractKeys($orObjectService, $this->createMock(LoggerInterface::class), $this->createMock(ITimeFactory::class))
		);

		$dispatcher = $this->createMock(IEventDispatcher::class);
		$dispatcher->method('dispatchTyped')->willReturnCallback(
			function (object $event): void {
				if ($event instanceof SynchronizationDeletionGuardedEvent === true) {
					$this->guardReports[] = 'event';
				}
			}
		);

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id) => match ($id) {
				SynchronizationContractService::class => $this->contracts,
				ILockingProvider::class => $this->createMock(ILockingProvider::class),
				IEventDispatcher::class => $dispatcher,
				'OCA\\OpenRegister\\Db\\SchemaMapper' => $this->slugMapper(['2' => 'item', '9' => 'line']),
				'OCA\\OpenRegister\\Db\\RegisterMapper' => $this->slugMapper(['1' => 'shop']),
				default => null,
			}
		);

		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(
			function (string|\Stringable $message): void {
				if (str_contains((string)$message, 'guard tripped') === true) {
					$this->guardReports[] = 'log';
				}
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		$logStore = ObjectServiceMockBuilder::make($this);
		$logStore->method('saveObject')->willReturnCallback(
			fn ($object, ...$rest) => ObjectServiceMockBuilder::objectEntity($this, $object, 'run-log')
		);

		$this->mappingService = $this->createMock(MappingService::class);
		$this->mappingService->method('executeMapping')->willReturnCallback(
			function ($mapping, array $input): array {
				if (in_array(($input['id'] ?? null), $this->unmappable, true) === true) {
					throw new RuntimeException('the mapping failed');
				}

				return $input;
			}
		);

		$this->service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs(
				[
					$this->callService,
					$this->mappingService,
					$container,
					$orObjectService,
					$this->createMock(ObjectService::class),
					$logger,
					new SynchronizationLogService($logStore, $this->createMock(IUserSession::class), $this->createMock(ISession::class)),
					$appConfig,
					$this->createMock(SynchronizationApprovalGate::class),
				]
			)
			->onlyMethods(['updateTarget'])
			->getMock();

		$this->service->method('updateTarget')->willReturnCallback(
			function (array $synchronizationContract, ...$rest) {
				// PHPUnit hands the arguments over by position: $rest[1] is $action.
				$action = ($rest[1] ?? 'save');
				if ($action === 'delete' || $action === 'purge') {
					$deleted = $synchronizationContract['targetId'];
					$this->targets = array_values(array_diff($this->targets, [$deleted, ($this->cascades[$deleted] ?? null)]));

					return array_merge($synchronizationContract, ['targetId' => null, 'targetLastAction' => $action]);
				}

				if (empty($synchronizationContract['targetId']) === true) {
					$synchronizationContract['targetId'] = (string)Uuid::v4();
				}

				$this->failWhenAsked('target');
				$this->writeTarget((string)$synchronizationContract['targetId']);
				if ($this->withSubObjects === true) {
					$this->storeSubObjectOf((int)$synchronizationContract['originId']);
				}

				return array_merge($synchronizationContract, ['targetLastAction' => 'create']);
			}
		);
	}//end setUp()

	/**
	 * An OpenRegister mapper that only knows the slugs of these ids.
	 *
	 * @param array<array-key, string> $slugs The slug per id.
	 *
	 * @return object
	 */
	private function slugMapper(array $slugs): object {
		return new class($slugs) {

			/**
			 * Constructor.
			 *
			 * @param array<array-key, string> $slugs The slug per id.
			 */
			public function __construct(private readonly array $slugs) {
			}//end __construct()

			/**
			 * Read the register or schema with this id.
			 *
			 * @param string|int $id            The id.
			 * @param bool       $_rbac         Not used.
			 * @param bool       $_multitenancy Not used.
			 *
			 * @return object
			 */
			public function find(string|int $id, bool $_rbac = true, bool $_multitenancy = true): object {
				$slug = ($this->slugs[$id] ?? throw new DoesNotExistException('not found'));

				return new class($slug) {

					/**
					 * Constructor.
					 *
					 * @param string $slug The slug.
					 */
					public function __construct(private readonly string $slug) {
					}//end __construct()

					/**
					 * The slug.
					 *
					 * @return string
					 */
					public function getSlug(): string {
						return $this->slug;
					}//end getSlug()
				};
			}//end find()
		};
	}//end slugMapper()

	/**
	 * An OpenRegister object service over the in-memory contracts and targets.
	 *
	 * @return ORObjectService&MockObject
	 */
	private function storeBackedObjectService() {
		$orObjectService = ObjectServiceMockBuilder::make($this);

		$orObjectService->method('saveObject')->willReturnCallback(
			function ($object, ?string $register = null, ?string $schema = null, ?string $uuid = null, ...$rest) {
				$key = (string)($uuid ?? ($object['uuid'] ?? 'saved'));
				if ($schema === 'synchronization_contract') {
					$this->failWhenAsked('claim');
					$object['uuid'] = $key;
					// OpenRegister stores only what the contract schema declares.
					unset($object['absentAtSource'], $object['sourceAbsentSince'], $object['endedAt'], $object['sourceLastSeen']);
					$this->contractStore[$key] = $object;
				}

				if ($schema === '2' && ($object['absentAtSource'] ?? false) === true) {
					$this->absentTargets[] = $key;
				}

				return ObjectServiceMockBuilder::objectEntity($this, is_array($object) ? $object : [], $key);
			}
		);

		$orObjectService->method('find')->willReturnCallback(
			function ($id, ?string $register = null, ?string $schema = null, ...$rest) {
				$payload = match ($schema) {
					'synchronization_contract' => ($this->contractStore[(string)$id] ?? null),
					'synchronization' => $this->synchronization(),
					'2', 'item' => in_array((string)$id, $this->targets, true) ? ['name' => 'target'] : null,
					default => ['location' => 'https://example.test', 'enabled' => true],
				};
				if (in_array($id, $this->unreadableTargets, true) === true) {
					throw new RuntimeException('database went away');
				}

				if ($payload === null) {
					throw new DoesNotExistException('not found');
				}

				$entity = ObjectServiceMockBuilder::objectEntity($this, $payload, $schema === 'synchronization' ? self::SYNC_ID : (string)$id);
				$entity->setRegister('1');
				$entity->setSchema($this->targetSchemas[(string)$id] ?? '2');

				return $entity;
			}
		);

		$orObjectService->method('findAll')->willReturnCallback(
			function (array $config = [], ...$rest) {
				$filters = ($config['filters'] ?? []);
				if (($filters['schema'] ?? null) === 'synchronization') {
					return ['results' => [ObjectServiceMockBuilder::objectEntity($this, $this->synchronization(), self::SYNC_ID)], 'total' => 1];
				}

				if (($filters['schema'] ?? null) !== 'synchronization_contract') {
					return ['results' => [], 'total' => 0];
				}

				if ($this->synchronizationFilterIgnored === true) {
					unset($filters['synchronizationId']);
				}

				$matches = [];
				foreach ($this->contractStore as $uuid => $payload) {
					if ($this->slugContractsHidden === true && $payload['synchronizationId'] === self::SLUG) {
						continue;
					}

					foreach (['originId', 'synchronizationId'] as $field) {
						// A list is an IN filter, as OpenRegister reads it.
						if (isset($filters[$field]) === true && in_array($payload[$field], (array)$filters[$field], true) === false) {
							continue 2;
						}
					}

					$matches[] = ObjectServiceMockBuilder::objectEntity($this, array_merge($payload, ['id' => (string)$uuid]), (string)$uuid);
				}

				return ['results' => $matches, 'total' => count($matches)];
			}
		);

		return $orObjectService;
	}//end storeBackedObjectService()

	/**
	 * The synchronization payload.
	 *
	 * @return array
	 */
	private function synchronization(): array {
		return [
			'id' => self::SYNC_ID,
			'slug' => self::SLUG,
			'name' => 'Both identifiers',
			'sourceId' => 'source-1',
			'sourceType' => 'api',
			'targetType' => 'register/schema',
			'targetId' => '1/2',
			'sourceConfig' => ['endpoint' => '/items', 'resultsPosition' => 'items', 'usesPagination' => true] + $this->extraSourceConfig,
		];
	}//end synchronization()

	/**
	 * Store a contract and the target object it points to.
	 *
	 * @param string $synchronizationId The identifier it is stored under.
	 * @param string $originId          The origin id.
	 * @param string $targetId          The target uuid.
	 *
	 * @return void
	 */
	private function storeContract(string $synchronizationId, string $originId, string $targetId): void {
		$uuid = 'contract-of-' . $targetId;
		$this->contractStore[$uuid] = [
			'uuid' => $uuid,
			'synchronizationId' => $synchronizationId,
			'originId' => $originId,
			'originHash' => 'old',
			'targetHash' => 'old',
			'targetId' => $targetId,
			'targetLastAction' => 'create',
			// Contracts stored first are older: the tie-break between two written contracts.
			'created' => sprintf('2026-12-01T00:%02d:00+00:00', count($this->contractStore)),
		];
		$this->writeTarget($targetId);
	}//end storeContract()

	/**
	 * Write the sub-object of an item and store its contract as the engine does.
	 *
	 * Its object is in another schema than the item, and its origin id is that of the next item.
	 *
	 * @param int $item The number of the item.
	 *
	 * @return void
	 */
	private function storeSubObjectOf(int $item): void {
		$originId = (string)($item + 1);
		$this->writeSubObject($originId);
		$this->callEngine('processSyncContract', self::SYNC_ID, ['id' => 'sub-' . $originId, 'originId' => $originId]);
	}//end storeSubObjectOf()

	/**
	 * Store a contract of a sub-object, and the object in its own schema.
	 *
	 * @param string $originId The origin id.
	 *
	 * @return array The contract.
	 */
	private function storeSubObjectContract(string $originId): array {
		$uuid = 'contract-of-sub-' . $originId;
		$this->contractStore[$uuid] = [
			'uuid' => $uuid,
			'synchronizationId' => self::SYNC_ID,
			'originId' => $originId,
			'targetId' => 'sub-' . $originId,
			'targetHash' => 'hash',
		];
		$this->writeSubObject($originId);

		return $this->contractStore[$uuid];
	}//end storeSubObjectContract()

	/**
	 * Write a sub-object in another schema than the items.
	 *
	 * @param string $originId The origin id.
	 *
	 * @return void
	 */
	private function writeSubObject(string $originId): void {
		$this->writeTarget('sub-' . $originId);
		$this->targetSchemas['sub-' . $originId] = '9';
	}//end writeSubObject()

	/**
	 * Record that a target object exists.
	 *
	 * @param string $targetId The target uuid.
	 *
	 * @return void
	 */
	private function writeTarget(string $targetId): void {
		if (in_array($targetId, $this->targets, true) === false) {
			$this->targets[] = $targetId;
		}
	}//end writeTarget()

	/**
	 * Let every engine run fetch these objects on page 1, then an empty page 2.
	 *
	 * @param array<int, array> $objects The source objects.
	 *
	 * @return void
	 */
	private function serveObjects(array $objects): void {
		$this->callService->method('call')->willReturnCallback(
			function (...$args) use ($objects) {
				$this->fetchedPages++;
				$body = json_encode(['items' => (($this->fetchedPages % 2) === 1) ? $objects : []]);

				return ObjectServiceMockBuilder::objectEntity(
					$this,
					['response' => ['statusCode' => 200, 'body' => $body, 'encoding' => 'UTF-8', 'headers' => []]],
					'call-' . $this->fetchedPages
				);
			}
		);
	}//end serveObjects()

	/**
	 * Fail a write when the test asks for it, and let the slug contracts be found again.
	 *
	 * @param string $step `claim` or `target`.
	 *
	 * @return void
	 */
	private function failWhenAsked(string $step): void {
		if ($this->failAt === $step) {
			$this->slugContractsHidden = false;
			throw new RuntimeException('the ' . $step . ' write failed');
		}
	}//end failWhenAsked()

	/**
	 * Run the engine over the source objects.
	 *
	 * @param array $sourceConfig Extra source configuration.
	 * @param array $conditions   The synchronization's conditions.
	 *
	 * @return void
	 */
	private function runEngine(array $sourceConfig = [], array $conditions = []): void {
		$synchronization = array_merge($this->synchronization(), ['conditions' => $conditions]);
		$synchronization['sourceConfig'] = array_merge($synchronization['sourceConfig'], $sourceConfig);
		$this->service->synchronize(synchronization: $synchronization);
	}//end runEngine()

	/**
	 * Call a private method of the engine.
	 *
	 * @param string $method    The method.
	 * @param mixed  ...$values Its arguments.
	 *
	 * @return mixed What it returns.
	 */
	private function callEngine(string $method, mixed ...$values): mixed {
		return (new ReflectionMethod(SynchronizationService::class, $method))->invoke($this->service, ...$values);
	}//end callEngine()

	/**
	 * Run the flow: match the page, write and commit it, then sweep.
	 *
	 * @param array<int, array> $objects The source objects.
	 * @param bool              $sweep   Whether the flow ends with a sweep step.
	 *
	 * @return string[] The target uuids the flow wrote.
	 */
	private function runFlowWithSweep(array $objects, bool $sweep = true): array {
		$l10n = $this->createMock(IL10N::class);
		$l10n->method('t')->willReturnArgument(0);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->createMock(IUser::class));
		$node = new ContractMatchNode(
			synchronizationContractService: $this->contracts,
			flowOwner: new FlowOwner(userManager: $users, userSession: $this->createMock(IUserSession::class), l10n: $l10n),
			l10n: $l10n,
			urlGenerator: $this->createMock(IURLGenerator::class),
			logger: $this->createMock(LoggerInterface::class)
		);

		$items = $node->execute(
			array_map(static fn (array $object): array => ['json' => $object], $objects),
			['synchronization' => self::SLUG],
			['triggeredBy' => 'alice', 'stepId' => 'step-contract']
		);

		$kept = [];
		foreach ($items as $item) {
			$decision = $item['json']['contract'];
			$kept[] = $decision['targetId'];
			$this->writeTarget($decision['targetId']);
			$this->contractStore[$decision['contractUuid']] = array_merge(
				($this->contractStore[$decision['contractUuid']] ?? []),
				[
					'uuid' => $decision['contractUuid'],
					'synchronizationId' => self::SLUG,
					'originId' => $decision['originId'],
					'originHash' => $decision['originHash'],
					'targetId' => $decision['targetId'],
					'targetLastAction' => 'updated',
				]
			);
		}

		if ($sweep === true) {
			$this->service->deleteInvalidObjects(synchronization: $this->synchronization(), synchronizedTargetIds: $kept);
		}

		return $kept;
	}//end runFlowWithSweep()

	/**
	 * Which contract is the older row, and how many objects with one contract are next to the double.
	 *
	 * @return array<string, array{0: bool, 1: int}>
	 */
	public static function alternatingRuns(): array {
		return [
			'engine contract older' => [true, 0],
			'flow contract older' => [false, 0],
			'engine contract older, 20 other objects' => [true, 20],
			'flow contract older, 20 other objects' => [false, 20],
		];
	}//end alternatingRuns()

	/**
	 * Alternating flow and engine runs leave one target object, and it keeps its uuid.
	 *
	 * @param bool $engineOlder Whether the engine's contract is the older row.
	 * @param int  $others      Source objects with one contract each.
	 *
	 * @return void
	 */
	#[DataProvider('alternatingRuns')]
	public function testFlowAndEngineSettleOnOneObject(bool $engineOlder, int $others): void {
		$stores = [[self::SYNC_ID, 'o-1', 'target-engine'], [self::SLUG, 'o-1', 'target-flow']];
		foreach (($engineOlder === true ? $stores : array_reverse($stores)) as $contract) {
			$this->storeContract(...$contract);
		}

		$objects = [['id' => 'o-1', 'name' => 'Double']];
		$otherTargets = [];
		for ($number = 1; $number <= $others; $number++) {
			$objects[] = ['id' => 'other-' . $number, 'name' => 'Other ' . $number];
			$otherTargets[] = 'target-other-' . $number;
			$this->storeContract(self::SYNC_ID, 'other-' . $number, 'target-other-' . $number);
		}

		$this->serveObjects($objects);

		$left = [];
		$runs = [1 => 'flow', 2 => 'engine', 3 => 'flow', 4 => 'engine'];
		foreach ($runs as $run => $kind) {
			if ($kind === 'flow') {
				$this->runFlowWithSweep($objects);
			} else {
				$this->runEngine();
			}

			$left[$run] = array_values(array_diff($this->targets, $otherTargets));
		}

		$this->assertSame(4, $this->fetchedPages, 'both engine runs fetched the source');
		// Both sides keep the older contract's object, whichever runs first.
		$older = ($engineOlder === true ? 'target-engine' : 'target-flow');
		$this->assertSame([$older], $left[1], 'the sweep left the object of the older contract');
		$this->assertSame([$older], $left[2], 'the engine went on with that object');
		$this->assertSame($left[2], $left[3]);
		$this->assertSame($left[2], $left[4]);
		$this->assertSame([], array_diff($otherTargets, $this->targets), 'no other object was deleted');
	}//end testFlowAndEngineSettleOnOneObject()

	/**
	 * Without a deletion pass (incremental engine, flow without a sweep) both sides still write the same object of a double.
	 *
	 * @return void
	 */
	public function testFlowAndEngineWriteTheSameObjectWithoutADeletionPass(): void {

		// The engine's contract is older, so the flow uses it too instead of the one under its own slug.
		$this->storeContract(self::SYNC_ID, 'o-1', 'target-engine');
		$this->storeContract(self::SLUG, 'o-1', 'target-flow');
		$objects = [['id' => 'o-1', 'name' => 'Double']];
		$this->serveObjects($objects);
		$incremental = array_merge($this->synchronization(), ['syncMode' => 'incremental']);

		$flowWrites = [];
		foreach ([1, 2] as $round) {
			$flowWrites = [...$flowWrites, ...$this->runFlowWithSweep($objects, sweep: false)];
			$this->service->synchronize(synchronization: $incremental, force: true);
			unset($round);
		}

		$this->assertSame(['target-engine', 'target-engine'], $flowWrites, 'the flow wrote the older contract\'s object');
		$this->assertArrayHasKey('targetLastSynced', $this->contractStore['contract-of-target-engine'], 'the engine synchronized through the same contract');
		$this->assertArrayNotHasKey('targetLastSynced', $this->contractStore['contract-of-target-flow'], 'the engine left the other contract alone');
		$this->assertContains('target-flow', $this->targets, 'no run deleted anything');
	}//end testFlowAndEngineWriteTheSameObjectWithoutADeletionPass()

	/**
	 * Every single-contract lookup of the contract service skips a contract whose object was deleted.
	 *
	 * @return void
	 */
	public function testContractServiceLookupsPreferAContractWithATarget(): void {
		$this->storeContract(self::SYNC_ID, 'o-1', 'target-engine');
		$this->storeContract(self::SLUG, 'o-1', 'target-flow');
		$this->contractStore['contract-of-target-engine']['targetId'] = null;

		$this->assertSame('target-flow', $this->contracts->findBySyncAndOrigin(self::SYNC_ID, 'o-1')['targetId']);
		$this->assertSame('target-flow', $this->contracts->findByOriginId('o-1')['targetId']);
		$this->assertSame('target-flow', $this->contracts->findTargetIdByOriginId('o-1'));
	}//end testContractServiceLookupsPreferAContractWithATarget()

	/**
	 * A destruction notice reaches the live object when another contract of the origin id has none left.
	 *
	 * @return void
	 */
	public function testDestructionNoticePrefersAContractWithATarget(): void {
		$this->storeContract(self::SYNC_ID, 'o-1', 'target-gone');
		$this->storeContract(self::SYNC_ID, 'o-1', 'target-live');
		$this->contractStore['contract-of-target-gone']['targetId'] = null;

		$outcome = $this->service->applySourceDestruction($this->synchronization(), ['o-1'], null);

		$this->assertSame('target-live', $outcome['targetId']);
		$this->assertNotContains('target-live', $this->targets);
	}//end testDestructionNoticePrefersAContractWithATarget()

	/**
	 * A destruction notice retires the object of every own contract of the record, not only the preferred one.
	 *
	 * @return void
	 */
	public function testDestructionNoticeRetiresTheObjectOfEveryContract(): void {
		$this->storeContract(self::SYNC_ID, 'o-1', 'target-engine');
		$this->storeContract(self::SLUG, 'o-1', 'target-flow');

		$outcome = $this->service->applySourceDestruction($this->synchronization(), ['o-1'], null);

		$this->assertSame('deleted', $outcome['outcome']);
		$this->assertSame('target-engine', $outcome['targetId'], 'the older contract is the preferred one');
		$this->assertSame(['target-flow' => ['outcome' => 'deleted']], $outcome['otherTargets']);
		$this->assertSame([], array_intersect(['target-engine', 'target-flow'], $this->targets), 'both objects are gone');
	}//end testDestructionNoticeRetiresTheObjectOfEveryContract()

	/**
	 * A notice leaves the object of a sub-object that shares the record's origin id alone.
	 *
	 * @return void
	 */
	public function testDestructionNoticeLeavesASubObjectWithTheSameOriginIdAlone(): void {
		$this->storeContract(self::SYNC_ID, 'o-1', 'target-engine');
		$this->storeSubObjectContract('o-1');

		$outcome = $this->service->applySourceDestruction($this->synchronization(), ['o-1'], null);

		$this->assertSame('target-engine', $outcome['targetId']);
		$this->assertArrayNotHasKey('otherTargets', $outcome);
		$this->assertContains('sub-o-1', $this->targets, 'the sub-object stays');
	}//end testDestructionNoticeLeavesASubObjectWithTheSameOriginIdAlone()

	/**
	 * After a notice no contract of the record still names the object it retired.
	 *
	 * @return void
	 */
	public function testDestructionNoticeEmptiesEveryContractOfTheRetiredObject(): void {
		$this->storeContract(self::SYNC_ID, 'o-1', 'target-engine');
		$this->storeSecondContractOf('target-engine');

		$outcome = $this->service->applySourceDestruction($this->synchronization(), ['o-1'], null);

		$this->assertSame('deleted', $outcome['outcome']);
		$this->assertArrayNotHasKey('otherTargets', $outcome);
		$this->assertSame([], array_values(array_filter(array_column($this->contractStore, 'targetId'))), 'no contract names the deleted object');
	}//end testDestructionNoticeEmptiesEveryContractOfTheRetiredObject()

	/**
	 * A destruction notice reaches the object of a contract a flow stored under the slug.
	 *
	 * @return void
	 */
	public function testDestructionNoticeFindsAContractStoredUnderTheSlug(): void {
		$this->storeContract(self::SLUG, 'o-1', 'target-flow');
		$this->storeContract(self::SLUG, 'o-2', 'target-other-record');

		$outcome = $this->service->applySourceDestruction($this->synchronization(), ['o-1'], null);

		$this->assertSame('target-flow', $outcome['targetId']);
		$this->assertSame(['target-other-record'], $this->targets);
	}//end testDestructionNoticeFindsAContractStoredUnderTheSlug()

	/**
	 * A destruction notice leaves another synchronization's object alone, even when the lookup returns its contract.
	 *
	 * @return void
	 */
	public function testDestructionNoticeIgnoresAnotherSynchronizationsContract(): void {
		$this->storeContract('another-synchronization', 'o-1', 'target-other');
		$this->synchronizationFilterIgnored = true;

		$outcome = $this->service->applySourceDestruction($this->synchronization(), ['o-1'], null);

		$this->assertSame(SynchronizationService::DESTRUCTION_NO_CONTRACT, $outcome['outcome']);
		$this->assertSame(['target-other'], $this->targets);
	}//end testDestructionNoticeIgnoresAnotherSynchronizationsContract()

	/**
	 * Every state the engine's contract can be in that must not win from a written flow object.
	 *
	 * @return array<string, array{0: array}>
	 */
	public static function engineContractsWithoutAnObject(): array {
		return [
			'emptied' => [['targetId' => null, 'targetLastAction' => 'delete']],
			'claimed' => [['targetLastAction' => 'claimed', 'originHash' => null, 'targetHash' => null]],
			'emptied, with a new uuid for an object that is not written' => [['targetLastAction' => 'delete']],
		];
	}//end engineContractsWithoutAnObject()

	/**
	 * The engine goes on with the flow's object, and with a third contract next to both, and creates nothing.
	 *
	 * @param array $state The state of the engine's older contract.
	 *
	 * @return void
	 */
	#[DataProvider('engineContractsWithoutAnObject')]
	public function testEngineUsesTheContractWhoseObjectIsWritten(array $state): void {
		$this->storeContract(self::SYNC_ID, 'o-1', 'target-engine');
		$this->storeContract(self::SYNC_ID, 'o-1', 'target-third');
		$this->storeContract(self::SLUG, 'o-1', 'target-flow');
		foreach (['target-engine', 'target-third'] as $unwritten) {
			$this->contractStore['contract-of-' . $unwritten] = array_merge($this->contractStore['contract-of-' . $unwritten], $state);
		}

		$this->targets = ['target-flow'];
		$this->serveObjects([['id' => 'o-1', 'name' => 'Double']]);

		$this->runEngine();
		$this->assertSame(['target-flow'], $this->targets);
		$this->assertNotSame('old', $this->contractStore['contract-of-target-flow']['originHash'], 'the engine updated the flow contract');

		$this->runEngine();
		$this->assertSame(['target-flow'], $this->targets);
	}//end testEngineUsesTheContractWhoseObjectIsWritten()

	/**
	 * Each lookup of the engine that needs one contract takes the one whose object is written.
	 *
	 * @return void
	 */
	public function testEngineLookupsPreferAWrittenTarget(): void {
		$this->storeContract(self::SYNC_ID, 'o-1', 'target-engine');
		$this->storeContract(self::SLUG, 'o-1', 'target-flow');
		$this->contractStore['contract-of-target-engine']['targetLastAction'] = 'claimed';

		$this->assertSame('target-flow', $this->callEngine('findContractBySyncAndOrigin', self::SYNC_ID, 'o-1')['targetId']);
		$this->assertSame('target-flow', $this->callEngine('findContractByOriginId', 'o-1')['targetId']);

		$changeSet = $this->callEngine('buildGateChangeSet', $this->synchronization(), [['id' => 'o-1', 'name' => 'Changed']], false);
		$this->assertStringContainsString('target-flow', json_encode($changeSet));
		$this->assertStringNotContainsString('target-engine', json_encode($changeSet));
	}//end testEngineLookupsPreferAWrittenTarget()

	/**
	 * By origin id alone, the synchronization's own contract is used, and another synchronization's is left alone.
	 *
	 * @param string $ownIdentifier The identifier the own contract is stored under.
	 *
	 * @return void
	 */
	#[DataProvider('ownIdentifiers')]
	public function testOwnContractGoesBeforeAnotherSynchronizations(string $ownIdentifier): void {
		$this->storeContract('other-sync', 'o-1', 'target-other');
		$this->storeContract($ownIdentifier, 'o-1', 'target-own');
		$this->contractStore['contract-of-target-own']['targetId'] = null;
		$this->targets = ['target-other'];
		$other = $this->contractStore['contract-of-target-other'];
		$this->serveObjects([['id' => 'o-1', 'name' => 'Shared']]);

		$this->assertSame('contract-of-target-own', $this->callEngine('findContractBySyncAndOrigin', self::SYNC_ID, 'o-1', true)['uuid']);
		$this->assertSame('contract-of-target-own', $this->callEngine('findContractByOriginId', 'o-1', self::SYNC_ID)['uuid']);
		$this->assertSame('contract-of-target-own', $this->contracts->findBySyncAndOrigin(self::SYNC_ID, 'o-1', true)['uuid']);

		$this->runEngine(['findContractByOriginIdOnly' => true]);

		$this->assertSame($other, $this->contractStore['contract-of-target-other']);
		$this->assertNotNull($this->contractStore['contract-of-target-own']['targetId']);
		$this->assertCount(2, $this->targets);
	}//end testOwnContractGoesBeforeAnotherSynchronizations()

	/**
	 * A sub-object and a pushed object also use the synchronization's own contract, not another one's.
	 *
	 * @return void
	 */
	public function testSubObjectAndPushedObjectUseTheOwnContract(): void {
		$this->storeContract('other-sync', 'o-1', 'target-other');
		$this->storeContract(self::SLUG, 'o-1', 'target-own');
		$other = $this->contractStore['contract-of-target-other'];

		$this->callEngine('processSyncContract', self::SYNC_ID, ['id' => 'target-sub', 'originId' => 'o-1']);
		$this->assertSame($other, $this->contractStore['contract-of-target-other']);
		$this->assertSame('target-sub', $this->contractStore['contract-of-target-own']['targetId']);

		$this->service->synchronizeToTarget(ObjectServiceMockBuilder::objectEntity($this, ['id' => 'o-1', 'name' => 'Pushed'], 'o-1'));
		$this->assertSame($other, $this->contractStore['contract-of-target-other']);
		$this->assertContains('target-sub', $this->targets);
	}//end testSubObjectAndPushedObjectUseTheOwnContract()

	/**
	 * The identifiers the synchronization's own contract can be stored under.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function ownIdentifiers(): array {
		return ['uuid' => [self::SYNC_ID], 'slug' => [self::SLUG]];
	}//end ownIdentifiers()

	/**
	 * The sweep for the uuid deletes the object of a contract the flow stored under the slug.
	 *
	 * @return void
	 */
	public function testSweepDeletesTheMissingObjectOfAContractStoredUnderTheSlug(): void {
		$this->storeContract(self::SLUG, 'o-present', 'target-present');
		$this->storeContract(self::SLUG, 'o-missing', 'target-missing');

		$deleted = $this->service->deleteInvalidObjects(
			synchronization: $this->synchronization(),
			synchronizedTargetIds: ['target-present']
		);

		$this->assertSame(1, $deleted);
		$this->assertSame(['target-present'], $this->targets);
		$this->assertNull($this->contractStore['contract-of-target-missing']['targetId']);
		$this->assertSame('target-present', $this->contractStore['contract-of-target-present']['targetId']);
	}//end testSweepDeletesTheMissingObjectOfAContractStoredUnderTheSlug()

	/**
	 * Store one contract per identifier for each of a number of source objects.
	 *
	 * @param int $count The number of source objects.
	 *
	 * @return string[] The engine's target uuids.
	 */
	private function storeDoubles(int $count): array {
		$engineTargets = [];
		for ($number = 1; $number <= $count; $number++) {
			$engineTargets[] = 'target-engine-' . $number;
			$this->storeContract(self::SYNC_ID, 'double-' . $number, 'target-engine-' . $number);
			$this->storeContract(self::SLUG, 'double-' . $number, 'target-flow-' . $number);
		}

		return $engineTargets;
	}//end storeDoubles()

	/**
	 * Many duplicates do not trip the ratio guard, and are all deleted.
	 *
	 * @return void
	 */
	public function testDuplicatesAreDeletedWithoutTrippingTheRatioGuard(): void {
		$kept = $this->storeDoubles(5);

		$guardInfo = null;
		$deleted = $this->service->deleteInvalidObjects(
			synchronization: $this->synchronization(),
			synchronizedTargetIds: $kept,
			guardInfo: $guardInfo
		);

		$this->assertSame(5, $deleted);
		$this->assertSame($kept, $this->targets);
		$this->assertFalse($guardInfo['guarded']);
		$this->assertEquals(0, $guardInfo['ratio']);
	}//end testDuplicatesAreDeletedWithoutTrippingTheRatioGuard()

	/**
	 * Source objects that disappeared next to 10 doubles, and the ratio they must give.
	 *
	 * @return array<string, array{0: int, 1: bool, 2: int, 3: int, 4?: bool}>
	 */
	public static function disappearances(): array {
		return [
			// 2 of 22 contracts is under 10%, but 2 of 12 source objects is not.
			'two objects with one contract' => [2, false, 2, 12],
			'four objects with both contracts' => [4, true, 4, 14],
			'two objects, both targets of the doubles kept' => [2, false, 2, 12, true],
		];
	}//end disappearances()

	/**
	 * Duplicates do not hide source objects that really disappeared: the guard trips and nothing is deleted.
	 *
	 * @param int  $gone       The number of source objects that disappeared.
	 * @param bool $doubled    Whether they have both contracts.
	 * @param int  $candidates The expected candidate count.
	 * @param int  $total      The expected total.
	 * @param bool $bothKept   Whether the run kept both targets of every double.
	 *
	 * @return void
	 */
	#[DataProvider('disappearances')]
	public function testDuplicatesDoNotHideAMassDisappearance(int $gone, bool $doubled, int $candidates, int $total, bool $bothKept = false): void {
		$kept = $this->storeDoubles(10);
		if ($bothKept === true) {
			$kept = $this->targets;
		}

		for ($number = 1; $number <= $gone; $number++) {
			$this->storeContract(self::SYNC_ID, 'gone-' . $number, 'target-gone-' . $number);
			if ($doubled === true) {
				$this->storeContract(self::SLUG, 'gone-' . $number, 'target-gone-flow-' . $number);
			}
		}

		$before = $this->targets;
		$guardInfo = null;
		$deleted = $this->service->deleteInvalidObjects(
			synchronization: $this->synchronization(),
			synchronizedTargetIds: $kept,
			guardInfo: $guardInfo
		);

		$this->assertSame(0, $deleted);
		$this->assertSame($before, $this->targets);
		$this->assertSame('ratio_threshold_exceeded', $guardInfo['reason']);
		$this->assertSame($candidates, $guardInfo['candidateCount']);
		$this->assertSame($total, $guardInfo['totalContracts']);
	}//end testDuplicatesDoNotHideAMassDisappearance()

	/**
	 * Why the kept contract of a double names no existing object.
	 *
	 * @return array<string, array{0: string, 1: bool}>
	 */
	public static function missingKeptObjects(): array {
		$cases = [];
		foreach (['deleted by hand', 'claimed', 'in another schema', 'unreadable'] as $why) {
			$cases[$why] = [$why, false];
			$cases[$why . ', forced deletion'] = [$why, true];
		}

		return $cases;
	}//end missingKeptObjects()

	/**
	 * The only live object of a source object is never deleted as a duplicate, nor is a third one next to it.
	 *
	 * @param string $why   Why the kept contract names no existing object.
	 * @param bool   $force Whether the deletion is forced.
	 *
	 * @return void
	 */
	#[DataProvider('missingKeptObjects')]
	public function testTheOnlyLiveObjectIsNotDeletedAsADuplicate(string $why, bool $force): void {
		$kept = $this->storeDoubles(10);
		$this->storeContract(self::SLUG, 'double-1', 'target-third');
		foreach ($kept as $targetId) {
			match ($why) {
				'claimed' => $this->contractStore['contract-of-' . $targetId]['targetLastAction'] = 'claimed',
				'in another schema' => $this->targetSchemas[$targetId] = '9',
				'unreadable' => $this->unreadableTargets[] = $targetId,
				default => null,
			};
		}

		if (in_array($why, ['deleted by hand', 'claimed'], true) === true) {
			$this->targets = array_values(array_diff($this->targets, $kept));
		}

		$before = $this->targets;
		$guardInfo = null;
		$deleted = $this->service->deleteInvalidObjects(
			synchronization: $this->synchronization(),
			synchronizedTargetIds: $kept,
			forceDeletion: $force,
			guardInfo: $guardInfo
		);

		$this->assertSame(0, $deleted);
		$this->assertSame($before, $this->targets);
		$this->assertFalse($guardInfo['guarded']);
		$this->assertEquals(0, $guardInfo['ratio']);
	}//end testTheOnlyLiveObjectIsNotDeletedAsADuplicate()

	/**
	 * The engine goes on with a finished contract whose object was deleted by hand; the flow's live object stays.
	 *
	 * @return void
	 */
	public function testEngineRunKeepsTheLiveObjectNextToAContractWithoutOne(): void {
		$objects = [];
		for ($number = 1; $number <= 10; $number++) {
			$objects[] = ['id' => 'o-' . $number, 'name' => 'Object ' . $number];
			$this->storeContract(self::SYNC_ID, 'o-' . $number, 'target-engine-' . $number);
		}

		$this->serveObjects($objects);
		$this->runEngine();
		$this->targets = [];
		foreach (array_keys($objects) as $index) {
			$this->storeContract(self::SLUG, 'o-' . ($index + 1), 'target-flow-' . ($index + 1));
		}

		$live = $this->targets;
		$this->runEngine();
		$this->runEngine();

		$this->assertSame([], array_diff($live, $this->targets));
	}//end testEngineRunKeepsTheLiveObjectNextToAContractWithoutOne()

	/**
	 * Every duplicate of a kept object that exists is deleted, also when there are two.
	 *
	 * @return void
	 */
	public function testBothDuplicatesOfAKeptObjectAreDeleted(): void {
		$kept = $this->storeDoubles(1);
		$this->storeContract(self::SLUG, 'double-1', 'target-third');

		$this->assertSame(2, $this->service->deleteInvalidObjects(synchronization: $this->synchronization(), synchronizedTargetIds: $kept));
		$this->assertSame($kept, $this->targets);
	}//end testBothDuplicatesOfAKeptObjectAreDeleted()

	/**
	 * Which deletion takes the kept object with it: that of a disappeared object, or of an earlier duplicate.
	 *
	 * @return array<string, array{0: string, 1: string[]}>
	 */
	public static function cascadingDeletions(): array {
		return [
			'a disappeared object' => ['target-gone', ['target-flow-1', 'target-third']],
			'an earlier duplicate' => ['target-flow-1', ['target-third']],
		];
	}//end cascadingDeletions()

	/**
	 * A double is not deleted any more once an earlier deletion in the same pass took the kept object with it.
	 *
	 * @param string   $deleted The target whose deletion takes the kept object with it.
	 * @param string[] $left    The targets that must be left.
	 *
	 * @return void
	 */
	#[DataProvider('cascadingDeletions')]
	public function testADoubleStaysWhenTheKeptObjectGoesDuringThePass(string $deleted, array $left): void {
		$kept = $this->storeDoubles(1);
		$this->storeContract(self::SLUG, 'double-1', 'target-third');
		$this->storeContract(self::SYNC_ID, 'gone', 'target-gone');
		$this->cascades = [$deleted => $kept[0]];

		$this->service->deleteInvalidObjects(synchronization: $this->synchronization(), synchronizedTargetIds: $kept);

		$this->assertSame($left, $this->targets);
	}//end testADoubleStaysWhenTheKeptObjectGoesDuringThePass()

	/**
	 * An item with an empty id in the source does not protect the targets of contracts without an origin id.
	 *
	 * @return void
	 */
	public function testAnEmptySeenOriginIdProtectsNothing(): void {
		$this->storeContract(self::SYNC_ID, '', 'target-without-origin');
		$this->storeContract(self::SYNC_ID, 'o-1', 'target-1');

		$deleted = $this->service->deleteInvalidObjects(
			synchronization: $this->synchronization(),
			synchronizedTargetIds: ['target-1'],
			seenOriginIds: ['', 'o-1']
		);

		$this->assertSame(1, $deleted);
		$this->assertSame(['target-1'], $this->targets);
	}//end testAnEmptySeenOriginIdProtectsNothing()

	/**
	 * A kept object that is still in the write buffer is written before its existence is checked.
	 *
	 * @return void
	 */
	public function testABufferedWriteIsFlushedBeforeTheExistenceCheck(): void {
		$kept = $this->storeDoubles(1);
		$this->targets = ['target-flow-1'];
		$this->orObjectService->method('saveObjects')->willReturnCallback(
			function () use ($kept) {
				$this->writeTarget($kept[0]);

				return [];
			}
		);
		$this->callEngine('bufferTargetWrite', '1', '2', $kept[0], ['id' => $kept[0]], []);

		$this->service->deleteInvalidObjects(synchronization: $this->synchronization(), synchronizedTargetIds: $kept);

		$this->assertSame($kept, $this->targets);
	}//end testABufferedWriteIsFlushedBeforeTheExistenceCheck()

	/**
	 * The steps at which writing the item can fail.
	 *
	 * @return array<string, array{0: string}>
	 */
	public static function failingWrites(): array {
		return ['the new contract is claimed, the object is not written' => ['target'], 'the new contract is not saved' => ['claim']];
	}//end failingWrites()

	/**
	 * A source object the run saw keeps its object when the lookup missed its contract and the write failed.
	 *
	 * @param string $failAt The write that fails.
	 *
	 * @return void
	 */
	#[DataProvider('failingWrites')]
	public function testAnObjectTheRunSawButFailedToWriteStays(string $failAt): void {
		$objects = [['id' => 'o-1', 'name' => 'Missed']];
		for ($number = 1; $number <= 20; $number++) {
			$objects[] = ['id' => 'other-' . $number, 'name' => 'Other'];
			$this->storeContract(self::SYNC_ID, 'other-' . $number, 'target-other-' . $number);
		}

		$this->storeContract(self::SLUG, 'o-1', 'target-flow');
		$this->serveObjects($objects);
		$before = $this->targets;
		$this->slugContractsHidden = true;
		$this->failAt = $failAt;

		$this->runEngine();

		$this->assertFalse($this->slugContractsHidden, 'the write was tried and failed');
		$this->assertSame($before, $this->targets);
	}//end testAnObjectTheRunSawButFailedToWriteStays()

	/**
	 * The object of an item the conditions reject is still deleted.
	 *
	 * @return void
	 */
	public function testTheObjectOfARejectedItemIsDeleted(): void {
		$objects = [];
		for ($number = 1; $number <= 20; $number++) {
			$objects[] = ['id' => 'o-' . $number, 'name' => ($number === 1) ? 'Rejected' : 'Accepted'];
			$this->storeContract(self::SYNC_ID, 'o-' . $number, 'target-' . $number);
		}

		$this->serveObjects($objects);
		$this->runEngine([], ['==' => [['var' => 'name'], 'Accepted']]);

		$this->assertCount(19, $this->targets);
		$this->assertNotContains('target-1', $this->targets);
	}//end testTheObjectOfARejectedItemIsDeleted()

	/**
	 * A table row goes when its source object disappeared, and stays when its source object is kept or seen.
	 *
	 * @return void
	 */
	public function testOnlyRowsOfDisappearedSourceObjectsAreDeleted(): void {
		$kept = $this->storeDoubles(1);
		$this->storeContract(self::SYNC_ID, 'seen', 'row-seen');
		$this->storeContract(self::SYNC_ID, 'gone', 'row-gone');

		$deleted = $this->service->deleteInvalidObjects(
			synchronization: array_merge($this->synchronization(), ['targetType' => 'nextcloud-table']),
			synchronizedTargetIds: $kept,
			seenOriginIds: ['seen']
		);

		$this->assertSame(1, $deleted);
		$this->assertSame(['target-engine-1', 'target-flow-1', 'row-seen'], $this->targets);
	}//end testOnlyRowsOfDisappearedSourceObjectsAreDeleted()

	/**
	 * A small synchronization with a duplicate still does not lose every object at once.
	 *
	 * @return void
	 */
	public function testASmallSynchronizationStillKeepsItsLastObjects(): void {
		$this->storeDoubles(1);

		$guardInfo = null;
		$deleted = $this->service->deleteInvalidObjects(synchronization: $this->synchronization(), synchronizedTargetIds: [], guardInfo: $guardInfo);

		$this->assertSame(0, $deleted);
		$this->assertTrue($guardInfo['guarded']);
	}//end testASmallSynchronizationStillKeepsItsLastObjects()

	/**
	 * A delete restricted to one object is not stopped by duplicates and removes both its objects.
	 *
	 * @return void
	 */
	public function testARestrictedDeleteRemovesBothObjectsOfItsOriginId(): void {
		$this->storeDoubles(2);

		$deleted = $this->service->deleteInvalidObjects(
			synchronization: $this->synchronization(),
			synchronizedTargetIds: [],
			deleteRestriction: true,
			data: ['id' => 'double-1']
		);

		$this->assertSame(2, $deleted);
		$this->assertSame(['target-engine-2', 'target-flow-2'], $this->targets);
	}//end testARestrictedDeleteRemovesBothObjectsOfItsOriginId()

	/**
	 * Items whose sub-object has the next item's origin id keep it, run after run.
	 *
	 * @return void
	 */
	public function testSubObjectsWithTheOriginIdOfAnItemAreKept(): void {
		$this->withSubObjects = true;
		$objects = [];
		$subObjects = [];
		for ($number = 1; $number <= 12; $number++) {
			$objects[] = ['id' => (string)$number, 'name' => 'Order ' . $number];
			$subObjects[] = 'sub-' . ($number + 1);
		}

		$this->serveObjects($objects);
		$this->runEngine();
		$items = array_values(array_diff($this->targets, $subObjects));
		$this->runEngine();

		$this->assertCount(12, $items);
		// Item 13 does not exist, so the run cannot know that `sub-13` is still there.
		$this->assertSame(['sub-13'], array_values(array_diff([...$items, ...$subObjects], $this->targets)));

		$itemContracts = array_filter($this->contractStore, static fn (array $contract): bool => isset($contract['originHash']));
		$this->assertEqualsCanonicalizing($items, array_column($itemContracts, 'targetId'), 'each item keeps its own object');
	}//end testSubObjectsWithTheOriginIdOfAnItemAreKept()

	/**
	 * The target the synchronization names, and the schema its second object is in.
	 *
	 * @return array<string, array{0: string, 1: string, 2: string, 3: bool}>
	 */
	public static function duplicateScopes(): array {
		return [
			'ids, second object in the schema' => ['1/2', '2', '2', true],
			'ids, second object in another schema' => ['1/2', '2', '9', false],
			'ids, kept object in another schema' => ['1/2', '9', '2', false],
			'ids, another register' => ['7/2', '2', '2', false],
			'slugs, second object in the schema' => ['shop/item', '2', '2', true],
			'slugs, second object in another schema' => ['shop/item', '2', '9', false],
			'slugs, kept object in another schema' => ['shop/item', '9', '2', false],
			'slugs, another register' => ['archive/item', '2', '2', false],
			'slugs, second object in a schema that cannot be read' => ['shop/item', '2', '404', false],
			'ids, second object without a schema' => ['1/2', '2', '', false],
		];
	}//end duplicateScopes()

	/**
	 * A duplicate is deleted only when it and the kept object are both confirmed to be in the target register and schema.
	 *
	 * @param string $targetId     The synchronization's target.
	 * @param string $keptSchema   The schema of the kept object.
	 * @param string $doubleSchema The schema of the second object.
	 * @param bool   $isDeleted    Whether the second object must be deleted.
	 *
	 * @return void
	 */
	#[DataProvider('duplicateScopes')]
	public function testADuplicateIsDeletedOnlyInTheTargetSchema(string $targetId, string $keptSchema, string $doubleSchema, bool $isDeleted): void {
		$kept = $this->storeDoubles(1);
		$this->targetSchemas = [$kept[0] => $keptSchema, 'target-flow-1' => $doubleSchema];

		$deleted = $this->service->deleteInvalidObjects(
			synchronization: array_merge($this->synchronization(), ['targetId' => $targetId]),
			synchronizedTargetIds: $kept,
			forceDeletion: true
		);

		$this->assertSame((int)$isDeleted, $deleted);
		$this->assertSame($isDeleted === false, in_array('target-flow-1', $this->targets, true));
		$this->assertContains($kept[0], $this->targets);
	}//end testADuplicateIsDeletedOnlyInTheTargetSchema()

	/**
	 * Spared sub-objects do not count as disappeared, so they do not make the guard block the items that really disappeared.
	 *
	 * @return void
	 */
	public function testSparedSubObjectsDoNotTripTheGuard(): void {
		$kept = [];
		for ($number = 1; $number <= 40; $number++) {
			$this->storeContract(self::SYNC_ID, (string)$number, 'item-' . $number);
			if ($number > 3) {
				$kept[] = 'item-' . $number;
			}
		}

		// 3 of 42 is under 10%: the two sub-objects have the origin ids of kept items, so they stay and do not count.
		$this->storeSubObjectContract('10');
		$this->storeSubObjectContract('20');

		$guardInfo = null;
		$deleted = $this->service->deleteInvalidObjects(
			synchronization: $this->synchronization(),
			synchronizedTargetIds: $kept,
			guardInfo: $guardInfo
		);

		$this->assertSame(3, $deleted);
		$this->assertFalse($guardInfo['guarded'], 'the guard did not trip');
		$this->assertSame(3 / 42, $guardInfo['ratio']);
		$this->assertSame([], array_intersect(['item-1', 'item-2', 'item-3'], $this->targets), 'the disappeared items are gone');
		$this->assertCount(39, $this->targets, 'the 37 kept items and both sub-objects stay');
	}//end testSparedSubObjectsDoNotTripTheGuard()

	/**
	 * An item whose object was deleted gets a new one and does not take over the sub-object with its origin id.
	 *
	 * @return void
	 */
	public function testAnItemDoesNotTakeOverASubObjectWithItsOriginId(): void {
		$this->storeContract(self::SYNC_ID, '2', 'item-2');
		$this->contractStore['contract-of-item-2'] = array_merge(
			$this->contractStore['contract-of-item-2'],
			['targetId' => null, 'targetLastAction' => 'delete']
		);
		$this->targets = [];
		$subContract = $this->storeSubObjectContract('2');
		$this->serveObjects([['id' => '2', 'name' => 'Order 2']]);

		$this->runEngine();

		$this->assertSame($subContract, $this->contractStore['contract-of-sub-2']);
		$this->assertNotContains($this->contractStore['contract-of-item-2']['targetId'], [null, 'sub-2']);
	}//end testAnItemDoesNotTakeOverASubObjectWithItsOriginId()

	/**
	 * A sub-object and an item with the same origin id each keep their own contract and object when they are written.
	 *
	 * @return void
	 */
	public function testASubObjectAndAnItemWithTheSameOriginIdKeepTheirOwnObject(): void {
		$this->storeContract(self::SYNC_ID, '2', 'item-2');
		$itemContract = $this->contractStore['contract-of-item-2'];
		$this->storeSubObjectContract('2');

		$this->callEngine('processSyncContract', self::SYNC_ID, ['id' => 'sub-2', 'originId' => '2']);
		$targetObject = $this->callEngine(
			'targetObjectWithIds',
			$itemContract,
			$this->synchronization(),
			['subObjects' => ['line' => []]],
			['originId' => '2', 'line' => ['originId' => '2']]
		);

		$this->assertSame($itemContract, $this->contractStore['contract-of-item-2']);
		$this->assertSame('sub-2', $this->contractStore['contract-of-sub-2']['targetId']);
		$this->assertSame('sub-2', $targetObject['line']['id']);
		$this->assertSame('item-2', $targetObject['id']);
	}//end testASubObjectAndAnItemWithTheSameOriginIdKeepTheirOwnObject()

	/**
	 * The policies that keep an object, each with the kind of run that goes first.
	 *
	 * @return array<string, array{0: string, 1: string[]}>
	 */
	public static function keepingPolicies(): array {
		return [
			'keepAndFlag, engine first' => ['keepAndFlag', ['engine', 'flow']],
			'keepAndFlag, flow first' => ['keepAndFlag', ['flow', 'engine']],
			'markEnded, engine first' => ['markEnded', ['engine', 'flow']],
			'markEnded, flow first' => ['markEnded', ['flow', 'engine']],
		];
	}//end keepingPolicies()

	/**
	 * Six alternating runs use one object and never mark it as gone from the source.
	 *
	 * @param string   $policy The disappearance policy.
	 * @param string[] $kinds  The kinds of run, in turn.
	 *
	 * @return void
	 */
	#[DataProvider('keepingPolicies')]
	public function testFlowAndEngineDoNotMarkEachOthersObjectAsGone(string $policy, array $kinds): void {
		$this->extraSourceConfig = ['disappearancePolicy' => $policy];
		$this->storeContract(self::SYNC_ID, 'o-1', 'target-engine');
		$this->storeContract(self::SLUG, 'o-1', 'target-flow');
		$objects = [['id' => 'o-1', 'name' => 'Double']];
		$this->serveObjects($objects);

		foreach ([...$kinds, ...$kinds, ...$kinds] as $kind) {
			$kind === 'flow' ? $this->runFlowWithSweep($objects) : $this->runEngine();
		}

		// Both sides use the older contract (the engine's, stored first), whichever runs first.
		$used = 'target-engine';
		$this->assertCount(6, $this->absentTargets, 'every run had a cleanup pass');
		$this->assertNotContains($used, $this->absentTargets);
		$this->assertContains($this->contractStore['contract-of-' . $used]['targetLastAction'], ['create', 'update', 'updated']);
	}//end testFlowAndEngineDoNotMarkEachOthersObjectAsGone()

	/**
	 * A source object that returns gets its marked object back, and the mark is gone from the contract.
	 *
	 * @return void
	 */
	public function testAReturningSourceObjectUsesItsMarkedObjectAgain(): void {
		$this->extraSourceConfig = ['disappearancePolicy' => 'keepAndFlag'];
		$this->storeContract(self::SYNC_ID, 'o-1', 'target-1');
		$this->service->deleteInvalidObjects(synchronization: $this->synchronization(), synchronizedTargetIds: [], forceDeletion: true);
		$this->assertSame('keepAndFlag', $this->contractStore['contract-of-target-1']['targetLastAction']);

		$this->serveObjects([['id' => 'o-1', 'name' => 'Back']]);
		$this->runEngine();

		$this->assertSame(['target-1'], $this->targets);
		$this->assertSame('target-1', $this->contractStore['contract-of-target-1']['targetId']);
		$this->assertSame('create', $this->contractStore['contract-of-target-1']['targetLastAction']);
	}//end testAReturningSourceObjectUsesItsMarkedObjectAgain()

	/**
	 * Two contracts on one target do not bring it back after the sweep deleted it.
	 *
	 * @return void
	 */
	public function testADeletedTargetDoesNotComeBackThroughASecondContract(): void {
		// The flow's contract is the older one, so the sweep retires the target with two contracts.
		$this->storeContract(self::SLUG, 'o-1', 'target-flow');
		$this->storeContract(self::SYNC_ID, 'o-1', 'target-engine');
		$this->storeSecondContractOf('target-engine');
		$objects = [['id' => 'o-1', 'name' => 'Double']];
		$this->serveObjects($objects);

		foreach (['flow', 'engine', 'flow', 'engine'] as $run => $kind) {
			$kind === 'flow' ? $this->runFlowWithSweep($objects) : $this->runEngine();
			$this->assertSame(['target-flow'], $this->targets, 'after run ' . $run);
		}
	}//end testADeletedTargetDoesNotComeBackThroughASecondContract()

	/**
	 * How a target is retired, and what its contracts then say.
	 *
	 * @return array<string, array{0: array, 1: string|null, 2: string}>
	 */
	public static function retirements(): array {
		$policy = static fn (string $name): array => ['sourceConfig' => ['disappearancePolicy' => $name]];

		return [
			'delete' => [$policy('delete'), null, 'delete'],
			'purge' => [$policy('purge'), null, 'purge'],
			'keepAndFlag' => [$policy('keepAndFlag'), 'target-gone', 'keepAndFlag'],
			'markEnded' => [$policy('markEnded'), 'target-gone', 'markEnded'],
			'a table row' => [['targetType' => 'nextcloud-table'], null, 'create'],
		];
	}//end retirements()

	/**
	 * Every contract that names a retired target follows it.
	 *
	 * @param array       $changes  What the synchronization says.
	 * @param string|null $targetId The target id the contracts must have.
	 * @param string      $action   The last action the second contract must have.
	 *
	 * @return void
	 */
	#[DataProvider('retirements')]
	public function testEveryContractOfARetiredTargetFollows(array $changes, ?string $targetId, string $action): void {
		$this->storeContract(self::SYNC_ID, 'gone', 'target-gone');
		$this->storeSecondContractOf('target-gone');

		$this->service->deleteInvalidObjects(
			synchronization: array_merge($this->synchronization(), $changes),
			synchronizedTargetIds: [],
			forceDeletion: true
		);

		$this->assertSame([$targetId, $targetId], array_values(array_column($this->contractStore, 'targetId')));
		$this->assertSame($action, $this->contractStore['contract-of-target-gone']['targetLastAction']);
	}//end testEveryContractOfARetiredTargetFollows()

	/**
	 * Store a second contract that names the target of an existing one.
	 *
	 * @param string $targetId The target.
	 *
	 * @return void
	 */
	private function storeSecondContractOf(string $targetId): void {
		$uuid = 'second-contract-of-' . $targetId;
		$this->contractStore[$uuid] = array_merge($this->contractStore['contract-of-' . $targetId], ['uuid' => $uuid]);
	}//end storeSecondContractOf()

	/**
	 * An item whose mapping fails is seen in the preview, as in the run: its target is not listed and does not trip the guard.
	 *
	 * @return void
	 */
	public function testTheChangeSetKeepsTheTargetOfAnItemThatFailsToMap(): void {
		$objects = [['id' => 'broken']];
		$this->storeContract(self::SYNC_ID, 'broken', 'target-broken');
		for ($number = 1; $number <= 9; $number++) {
			$objects[] = ['id' => 'other-' . $number];
			$this->storeContract(self::SYNC_ID, 'other-' . $number, 'target-other-' . $number);
		}

		// 1 of 11 disappeared is under 10%; counted as gone, the broken item would make it 2 of 11.
		$this->storeContract(self::SYNC_ID, 'gone', 'target-gone');
		$this->unmappable = ['broken'];
		$synchronization = $this->synchronization() + ['sourceTargetMapping' => 'mapping-1'];
		$before = $this->targets;

		$changeSet = $this->callEngine('buildGateChangeSet', $synchronization, $objects, true);
		$this->serveObjects($objects);
		$this->service->synchronize(synchronization: $synchronization);

		$this->assertSame([['originId' => 'gone', 'targetId' => 'target-gone']], $changeSet['removed']);
		$this->assertSame(['target-gone'], array_values(array_diff($before, $this->targets)), 'the run removes the same');
	}//end testTheChangeSetKeepsTheTargetOfAnItemThatFailsToMap()

	/**
	 * An item the conditions reject is not seen in the preview, as in the run: its target is listed as removed.
	 *
	 * @return void
	 */
	public function testTheChangeSetListsTheTargetOfAnItemTheConditionsReject(): void {
		$objects = [['id' => 'rejected']];
		$this->storeContract(self::SYNC_ID, 'rejected', 'target-rejected');
		for ($number = 1; $number <= 20; $number++) {
			$objects[] = ['id' => 'other-' . $number];
			$this->storeContract(self::SYNC_ID, 'other-' . $number, 'target-other-' . $number);
		}

		$conditions = ['!=' => [['var' => 'id'], 'rejected']];
		$before = $this->targets;

		$changeSet = $this->callEngine('buildGateChangeSet', array_merge($this->synchronization(), ['conditions' => $conditions]), $objects, true);
		$this->serveObjects($objects);
		$this->runEngine([], $conditions);

		$this->assertSame([['originId' => 'rejected', 'targetId' => 'target-rejected']], $changeSet['removed']);
		$this->assertSame(['target-rejected'], array_values(array_diff($before, $this->targets)), 'the run removes the same');
	}//end testTheChangeSetListsTheTargetOfAnItemTheConditionsReject()

	/**
	 * An item without an origin id that the conditions reject is skipped, in the preview as in the run: removals are still listed.
	 *
	 * @return void
	 */
	public function testTheChangeSetSkipsARejectedItemWithoutAnOriginId(): void {
		$objects = [['name' => 'no id']];
		for ($number = 1; $number <= 20; $number++) {
			$objects[] = ['id' => 'other-' . $number];
			$this->storeContract(self::SYNC_ID, 'other-' . $number, 'target-other-' . $number);
		}

		$this->storeContract(self::SYNC_ID, 'gone', 'target-gone');
		$conditions = ['!!' => [['var' => 'id']]];
		$before = $this->targets;

		$changeSet = $this->callEngine('buildGateChangeSet', array_merge($this->synchronization(), ['conditions' => $conditions]), $objects, true);
		$this->serveObjects($objects);
		$this->runEngine([], $conditions);

		$this->assertSame([['originId' => 'gone', 'targetId' => 'target-gone']], $changeSet['removed']);
		$this->assertSame(['target-gone'], array_values(array_diff($before, $this->targets)), 'the run removes the same');
	}//end testTheChangeSetSkipsARejectedItemWithoutAnOriginId()

	/**
	 * An item without an origin id lists no removals, because the run then deletes nothing.
	 *
	 * @return void
	 */
	public function testTheChangeSetListsNoRemovalsWhenAnItemHasNoOriginId(): void {
		$objects = [['name' => 'no id']];
		for ($number = 1; $number <= 20; $number++) {
			$objects[] = ['id' => 'other-' . $number];
			$this->storeContract(self::SYNC_ID, 'other-' . $number, 'target-other-' . $number);
		}

		// Without the item that has no origin id, `gone` (1 of 21) would be listed.
		$this->storeContract(self::SYNC_ID, 'gone', 'target-gone');

		$changeSet = $this->callEngine('buildGateChangeSet', $this->synchronization(), $objects, true);

		$this->assertSame([], $changeSet['removed']);
	}//end testTheChangeSetListsNoRemovalsWhenAnItemHasNoOriginId()

	/**
	 * The change set of a gated run lists exactly the targets the run then removes.
	 *
	 * @return void
	 */
	public function testTheChangeSetListsTheTargetsTheRunRemoves(): void {
		$this->storeDoubles(2);
		// The second target of `double-2` is in another schema, so the run leaves it alone.
		$this->targetSchemas['target-flow-2'] = '9';
		$this->storeSubObjectContract('double-1');
		$objects = [['id' => 'double-1'], ['id' => 'double-2']];
		for ($number = 1; $number <= 20; $number++) {
			$objects[] = ['id' => 'other-' . $number];
			$this->storeContract(self::SYNC_ID, 'other-' . $number, 'target-other-' . $number);
		}

		$this->storeContract(self::SYNC_ID, 'gone', 'target-gone');
		$before = $this->targets;

		$changeSet = $this->callEngine('buildGateChangeSet', $this->synchronization(), $objects, true);
		$this->assertSame($before, $this->targets, 'building the change set removes nothing');

		$this->serveObjects($objects);
		$this->runEngine();

		$this->assertSame(
			[['originId' => 'double-1', 'targetId' => 'target-flow-1'], ['originId' => 'gone', 'targetId' => 'target-gone']],
			$changeSet['removed']
		);
		$this->assertEqualsCanonicalizing(array_column($changeSet['removed'], 'targetId'), array_values(array_diff($before, $this->targets)));
	}//end testTheChangeSetListsTheTargetsTheRunRemoves()

	/**
	 * The change set lists no duplicate rows of a table, because the run leaves those alone.
	 *
	 * @return void
	 */
	public function testTheChangeSetListsNoDuplicateTableRows(): void {
		$this->storeDoubles(1);

		$changeSet = $this->callEngine(
			'buildGateChangeSet',
			array_merge($this->synchronization(), ['targetType' => 'nextcloud-table']),
			[['id' => 'double-1']],
			true
		);

		$this->assertSame([], $changeSet['removed']);
	}//end testTheChangeSetListsNoDuplicateTableRows()

	/**
	 * Source objects that are gone and new, the configuration, whether deletion is forced, and whether removals must be listed.
	 *
	 * @return array<string, array{0: int, 1: int, 2: array, 3: bool, 4: bool}>
	 */
	public static function guardedChangeSets(): array {
		return [
			'5 of 10 gone' => [5, 0, [], false, false],
			'5 of 10 gone, forced' => [5, 0, [], true, true],
			'5 of 10 gone, higher threshold' => [5, 0, ['deletionRatioThreshold' => 0.5], false, true],
			'5 of 10 gone, restricted deletion' => [5, 0, ['restrictDeletion' => true], false, true],
			'1 of 10 gone' => [1, 0, [], false, true],
			'2 of 10 gone' => [2, 0, [], false, false],
			'2 of 10 gone, 10 new ones' => [2, 10, [], false, true],
		];
	}//end guardedChangeSets()

	/**
	 * The change set lists removals only when the ratio guard lets the run do them, and reports no guarded deletion itself.
	 *
	 * @param int   $gone         The number of source objects that are gone.
	 * @param int   $new          The number of source objects without a contract.
	 * @param array $sourceConfig Extra source configuration.
	 * @param bool  $force        Whether deletion is forced.
	 * @param bool  $isListed     Whether the removals must be listed.
	 *
	 * @return void
	 */
	#[DataProvider('guardedChangeSets')]
	public function testTheChangeSetFollowsTheRatioGuard(int $gone, int $new, array $sourceConfig, bool $force, bool $isListed): void {
		$this->extraSourceConfig = $sourceConfig;
		$objects = [];
		for ($number = 1; $number <= 10; $number++) {
			$this->storeContract(self::SYNC_ID, 'o-' . $number, 'target-' . $number);
			if ($number > $gone) {
				$objects[] = ['id' => 'o-' . $number];
			}
		}

		for ($number = 1; $number <= $new; $number++) {
			$objects[] = ['id' => 'new-' . $number];
		}

		$this->storeContract(self::SLUG, 'o-10', 'target-double');
		$before = $this->targets;

		$changeSet = $this->callEngine('buildGateChangeSet', $this->synchronization(), $objects, true, $force);
		$this->assertSame($isListed === true ? ($gone + 1) : 0, $changeSet['counts']['removed']);
		$this->assertSame([], $this->guardReports);

		if (isset($sourceConfig['restrictDeletion']) === true) {
			return;
		}

		$this->serveObjects($objects);
		$this->service->synchronize(synchronization: $this->synchronization(), forceDeletion: $force);
		$this->assertCount($changeSet['counts']['removed'], array_diff($before, $this->targets), 'the run removes as many');
		$this->assertCount($isListed === true ? 0 : 2, $this->guardReports, 'the run itself logs and dispatches the guard');
	}//end testTheChangeSetFollowsTheRatioGuard()
}//end class
