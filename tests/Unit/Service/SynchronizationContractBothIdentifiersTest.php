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
		$this->callService = $this->createMock(CallService::class);
		$this->callService->method('applyConfigDot')->willReturnArgument(0);
		$this->contracts = new SynchronizationContractService($orObjectService, new SynchronizationContractKeys($orObjectService));

		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id) => match ($id) {
				SynchronizationContractService::class => $this->contracts,
				ILockingProvider::class => $this->createMock(ILockingProvider::class),
				default => null,
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		$logStore = ObjectServiceMockBuilder::make($this);
		$logStore->method('saveObject')->willReturnCallback(
			fn ($object, ...$rest) => ObjectServiceMockBuilder::objectEntity($this, $object, 'run-log')
		);

		$this->service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs(
				[
					$this->callService,
					$this->createMock(MappingService::class),
					$container,
					$orObjectService,
					$this->createMock(ObjectService::class),
					$this->createMock(LoggerInterface::class),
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
				if (($rest[1] ?? 'save') === 'delete') {
					$this->targets = array_values(array_diff($this->targets, [$synchronizationContract['targetId']]));

					return array_merge($synchronizationContract, ['targetId' => null, 'targetLastAction' => 'delete']);
				}

				if (empty($synchronizationContract['targetId']) === true) {
					$synchronizationContract['targetId'] = (string)Uuid::v4();
				}

				$this->writeTarget((string)$synchronizationContract['targetId']);

				return array_merge($synchronizationContract, ['targetLastAction' => 'create']);
			}
		);
	}//end setUp()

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
					$object['uuid'] = $key;
					$this->contractStore[$key] = $object;
				}

				return ObjectServiceMockBuilder::objectEntity($this, is_array($object) ? $object : [], $key);
			}
		);

		$orObjectService->method('find')->willReturnCallback(
			function ($id, ?string $register = null, ?string $schema = null, ...$rest) {
				$payload = match ($schema) {
					'synchronization_contract' => ($this->contractStore[(string)$id] ?? null),
					'synchronization' => $this->synchronization(),
					'2' => in_array((string)$id, $this->targets, true) ? ['name' => 'target'] : null,
					default => ['location' => 'https://example.test', 'enabled' => true],
				};
				if ($payload === null) {
					throw new DoesNotExistException('not found');
				}

				return ObjectServiceMockBuilder::objectEntity($this, $payload, $schema === 'synchronization' ? self::SYNC_ID : (string)$id);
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

				$matches = [];
				foreach ($this->contractStore as $uuid => $payload) {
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
			'sourceConfig' => ['endpoint' => '/items', 'resultsPosition' => 'items', 'usesPagination' => true],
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
		];
		$this->writeTarget($targetId);
	}//end storeContract()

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
	 * Run the engine over the source objects.
	 *
	 * @param array $sourceConfig Extra source configuration.
	 *
	 * @return void
	 */
	private function runEngine(array $sourceConfig = []): void {
		$synchronization = $this->synchronization();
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
	 *
	 * @return void
	 */
	private function runFlowWithSweep(array $objects): void {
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

		$this->service->deleteInvalidObjects(synchronization: $this->synchronization(), synchronizedTargetIds: $kept);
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
		$this->assertSame(['target-flow'], $left[1], 'the sweep left the object the flow uses');
		$this->assertSame(['target-flow'], $left[2], 'the engine went on with that object');
		$this->assertSame($left[2], $left[3]);
		$this->assertSame($left[2], $left[4]);
		$this->assertSame([], array_diff($otherTargets, $this->targets), 'no other object was deleted');
	}//end testFlowAndEngineSettleOnOneObject()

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
}//end class
