<?php

/**
 * Unit tests for the write-once guarantees of an extern-to-intern run (REQ-021).
 *
 * The requirement these pin: a synchronization NEVER writes an object that has
 * already been written, and one object that fails never stops the run; the
 * run carries on and records why that object failed.
 *
 * Every test drives the real synchronize() path with a real
 * SynchronizationContractService over a stateful in-memory contract store that
 * honours OpenRegister's `failIfExists`, so the contract claim, the lookup
 * index and the post-write save all see the same rows. Only the target write
 * (updateTarget) is replaced, and it records every object it writes.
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

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationContractKeys;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Exception\ObjectExistsException;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\Lock\ILockingProvider;
use OCP\Lock\LockedException;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Contract first, per-object isolation, the run lock and the failed-run log.
 *
 * @spec openspec/specs/synchronization-engine/spec.md#requirement-the-contract-is-persisted-before-the-after-rules-run-req-021
 */
class SynchronizationContractFirstTest extends TestCase {

	private const SYNC_ID = 'sync-contract-first';

	/**
	 * @var SynchronizationService&MockObject
	 */
	private $service;

	/**
	 * @var ORObjectService&MockObject
	 */
	private $orObjectService;

	/**
	 * @var CallService&MockObject
	 */
	private $callService;

	/**
	 * @var ILockingProvider&MockObject
	 */
	private $lockingProvider;

	/**
	 * Contract rows: uuid => payload.
	 *
	 * @var array<string, array>
	 */
	private array $contractStore = [];

	/**
	 * Every successful target write, by origin id, in order.
	 *
	 * @var array<int, string>
	 */
	private array $writes = [];

	/**
	 * The target uuid each write went to, in order.
	 *
	 * @var string[]
	 */
	private array $writtenTargetIds = [];

	/**
	 * The origin id of every target the deletion pass removed, in order.
	 *
	 * @var string[]
	 */
	private array $deletes = [];

	/**
	 * Origin ids whose target write throws (once each).
	 *
	 * @var array<string, bool>
	 */
	private array $failWriteFor = [];

	/**
	 * Origin ids whose post-write contract save throws.
	 *
	 * @var array<string, bool>
	 */
	private array $failContractSaveFor = [];

	/**
	 * Called when an origin's contract is claimed, to simulate another run.
	 *
	 * @var array<string, callable>
	 */
	private array $onClaim = [];

	/**
	 * Contracts in the store at the moment each target write started, by origin id.
	 *
	 * @var array<string, array|null>
	 */
	private array $contractAtWrite = [];

	/**
	 * Captured warnings and errors: [message, context].
	 *
	 * @var array<int, array{0: string, 1: array}>
	 */
	private array $logged = [];

	/**
	 * Run logs the log service saved.
	 *
	 * @var array<int, array>
	 */
	private array $savedRunLogs = [];

	/**
	 * Build the store-backed OpenRegister mock and the service.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->callService = $this->createMock(CallService::class);
		$this->callService->method('applyConfigDot')->willReturnArgument(0);

		$this->orObjectService->method('saveObject')->willReturnCallback(
			function ($object, ?string $register = null, ?string $schema = null, ?string $uuid = null, bool $_rbac = true, bool $_multitenancy = true, bool $silent = false, bool $_validation = true, bool $failIfExists = false) {
				if ($schema !== 'synchronization_contract') {
					return ObjectServiceMockBuilder::objectEntity($this, is_array($object) ? $object : [], (string)($uuid ?? 'saved'));
				}

				$key = (string)($uuid ?? ($object['uuid'] ?? ''));
				$originId = (string)($object['originId'] ?? '');

				if ($failIfExists === true) {
					if (isset($this->onClaim[$originId]) === true) {
						($this->onClaim[$originId])($key);
					}

					if (isset($this->contractStore[$key]) === true) {
						throw new ObjectExistsException('An object with identifier "' . $key . '" already exists.', $key);
					}
				}

				// Fails the save AFTER the target write (the claim already carries a targetId).
				if ($failIfExists === false && isset($this->failContractSaveFor[$originId]) === true) {
					unset($this->failContractSaveFor[$originId]);
					throw new \RuntimeException('database went away');
				}

				$object['uuid'] = $key;
				$this->contractStore[$key] = $object;

				return ObjectServiceMockBuilder::objectEntity($this, $object, $key);
			}
		);

		$this->orObjectService->method('find')->willReturnCallback(
			function ($id, ?string $register = null, ?string $schema = null, ...$rest) {
				if ($schema === 'synchronization_contract') {
					if (isset($this->contractStore[(string)$id]) === false) {
						throw new DoesNotExistException('not found');
					}

					return ObjectServiceMockBuilder::objectEntity($this, $this->contractStore[(string)$id], (string)$id);
				}

				return ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://example.test', 'enabled' => true], 'source-1');
			}
		);

		$this->orObjectService->method('findAll')->willReturnCallback(
			function (array $config = [], ...$rest) {
				$filters = ($config['filters'] ?? []);
				if (($filters['schema'] ?? null) !== 'synchronization_contract') {
					return ['results' => [], 'total' => 0];
				}

				$matches = [];
				foreach ($this->contractStore as $uuid => $payload) {
					if (isset($filters['originId']) === true
						&& in_array(($payload['originId'] ?? null), (array)$filters['originId'], true) === false
					) {
						continue;
					}

					// A list is an IN filter, as OpenRegister reads it.
					if (isset($filters['synchronizationId']) === true
						&& in_array(($payload['synchronizationId'] ?? null), (array)$filters['synchronizationId'], true) === false
					) {
						continue;
					}

					$matches[] = ObjectServiceMockBuilder::objectEntity($this, $payload, (string)$uuid);
				}

				return ['results' => $matches, 'total' => count($matches)];
			}
		);

		$logger = $this->createMock(LoggerInterface::class);
		$capture = function (string $message, array $context = []) {
			$this->logged[] = [$message, $context];
		};
		$logger->method('warning')->willReturnCallback($capture);
		$logger->method('error')->willReturnCallback($capture);

		$this->lockingProvider = $this->createMock(ILockingProvider::class);
		$contractService = new SynchronizationContractService($this->orObjectService, new SynchronizationContractKeys($this->orObjectService, $logger, $this->createMock(ITimeFactory::class)));
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id) => match ($id) {
				SynchronizationContractService::class => $contractService,
				ILockingProvider::class => $this->lockingProvider,
				default => null,
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		$logOrService = ObjectServiceMockBuilder::make($this);
		$logOrService->method('saveObject')->willReturnCallback(
			function ($object, ...$rest) {
				$this->savedRunLogs[] = $object;

				return ObjectServiceMockBuilder::objectEntity($this, $object, 'run-log-' . count($this->savedRunLogs));
			}
		);
		$logService = new SynchronizationLogService($logOrService, $this->createMock(\OCP\IUserSession::class), $this->createMock(\OCP\ISession::class));

		$this->service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs(
				[
					$this->callService,
					$this->createMock(MappingService::class),
					$container,
					$this->orObjectService,
					$this->createMock(ObjectService::class),
					$logger,
					$logService,
					$appConfig,
					$this->createMock(SynchronizationApprovalGate::class),
				]
			)
			->onlyMethods(['updateTarget'])
			->getMock();

		$this->service->method('updateTarget')->willReturnCallback(
			function (array $synchronizationContract, ...$rest) {
				$originId = (string)$synchronizationContract['originId'];
				$action = ($rest['action'] ?? 'save');
				if ($action !== 'save') {
					$this->deletes[] = $originId;

					return array_merge($synchronizationContract, ['targetId' => null, 'targetLastAction' => $action]);
				}

				$this->contractAtWrite[$originId] = $this->findStoredContract($originId);

				if (isset($this->failWriteFor[$originId]) === true) {
					unset($this->failWriteFor[$originId]);
					throw new \RuntimeException('target rejected ' . $originId);
				}

				$this->writes[] = $originId;
				$this->writtenTargetIds[] = (string)($synchronizationContract['targetId'] ?? '');

				// Like the real write: the object is saved under the uuid the contract names.
				return array_merge($synchronizationContract, ['targetLastAction' => 'create']);
			}
		);
	}//end setUp()

	/**
	 * The synchronization payload.
	 *
	 * @return array
	 */
	private function synchronization(): array {
		return [
			'id' => self::SYNC_ID,
			'name' => 'Contract first',
			'sourceId' => 'source-1',
			'sourceType' => 'api',
			'targetType' => 'register/schema',
			'targetId' => '1/2',
			'sourceConfig' => ['endpoint' => '/items', 'resultsPosition' => 'items', 'usesPagination' => true],
		];
	}//end synchronization()

	/**
	 * Every run fetches these objects on page 1, then an empty page 2.
	 *
	 * @param array<int, array> $objects The source objects.
	 *
	 * @return void
	 */
	private function source(array $objects): void {
		$page = 0;
		$this->callService->method('call')->willReturnCallback(
			function (...$args) use (&$page, $objects) {
				$page++;
				$items = (($page % 2) === 1) ? $objects : [];

				return ObjectServiceMockBuilder::objectEntity(
					$this,
					['response' => ['statusCode' => 200, 'body' => json_encode(['items' => $items]), 'encoding' => 'UTF-8', 'headers' => []]],
					'call-' . $page
				);
			}
		);
	}//end source()

	/**
	 * The stored contract of an origin id, or null.
	 *
	 * @param string $originId The origin id.
	 *
	 * @return array|null
	 */
	private function findStoredContract(string $originId): ?array {
		foreach ($this->contractStore as $payload) {
			if (($payload['originId'] ?? null) === $originId) {
				return $payload;
			}
		}

		return null;
	}//end findStoredContract()

	/**
	 * The uuid the engine derives for an origin's contract.
	 *
	 * @param string $originId The origin id.
	 *
	 * @return string
	 */
	private function contractUuid(string $originId): string {
		$namespace = (new \ReflectionClassConstant(SynchronizationService::class, 'TARGET_UUID_NAMESPACE'))->getValue();

		return (string)Uuid::v5(Uuid::fromString($namespace), 'contract|' . self::SYNC_ID . '|' . $originId);
	}//end contractUuid()

	/**
	 * Whether a captured warning or error contains a text.
	 *
	 * @param string $needle The text.
	 *
	 * @return bool
	 */
	private function loggedContains(string $needle): bool {
		foreach ($this->logged as [$message, $context]) {
			if (str_contains($message . ' ' . json_encode($context), $needle) === true) {
				return true;
			}
		}

		return false;
	}//end loggedContains()

	/**
	 * A new object has its contract, under its derived uuid, BEFORE it is written.
	 *
	 * @return void
	 */
	public function testANewObjectHasItsContractBeforeItIsWritten(): void {
		$this->source([['id' => 'o-1', 'name' => 'One']]);

		$this->service->synchronize(synchronization: $this->synchronization());

		$this->assertNotNull($this->contractAtWrite['o-1'], 'The contract exists when the target write starts');
		$this->assertSame($this->contractUuid('o-1'), $this->contractAtWrite['o-1']['uuid']);
		$this->assertArrayNotHasKey('originHash', $this->contractAtWrite['o-1'], 'Unfinished until the write succeeds');
		$this->assertCount(1, $this->contractStore, 'One contract row');
		$targetId = $this->contractAtWrite['o-1']['targetId'] ?? null;
		$this->assertNotEmpty($targetId, 'The claimed contract already names its target uuid');
		$this->assertSame([$targetId], $this->writtenTargetIds, 'The object is written under that uuid');
		$this->assertSame($targetId, $this->contractStore[$this->contractUuid('o-1')]['targetId']);
	}//end testANewObjectHasItsContractBeforeItIsWritten()

	/**
	 * A contract update lost after the write does not lead to a second object.
	 *
	 * The target uuid is random, but it is saved with the claim BEFORE the
	 * write, so the next run updates the object the first run wrote.
	 *
	 * @return void
	 */
	public function testALostContractUpdateDoesNotLeadToASecondObject(): void {
		$this->source([['id' => 'o-1']]);
		$this->failContractSaveFor['o-1'] = true;

		$this->service->synchronize(synchronization: $this->synchronization());
		$this->service->synchronize(synchronization: $this->synchronization());

		$this->assertSame(['o-1', 'o-1'], $this->writes, 'Run two retries the object');
		$this->assertCount(2, $this->writtenTargetIds);
		$this->assertSame($this->writtenTargetIds[0], $this->writtenTargetIds[1], 'Both writes go to the SAME object');
		$this->assertCount(1, $this->contractStore, 'One contract row');
		$this->assertSame([], $this->deletes, 'Nothing is deleted');
	}//end testALostContractUpdateDoesNotLeadToASecondObject()

	/**
	 * One failing object does not stop the run, and no object is ever written twice.
	 *
	 * @return void
	 */
	public function testAFailingObjectDoesNotStopTheRunAndNothingIsWrittenTwice(): void {
		$this->source([['id' => 'o-1', 'v' => 1], ['id' => 'o-2', 'v' => 2], ['id' => 'o-3', 'v' => 3]]);
		$this->failWriteFor['o-2'] = true;

		$first = $this->service->synchronize(synchronization: $this->synchronization());

		$this->assertSame(['o-1', 'o-3'], $this->writes, 'The run carried on past o-2');
		$this->assertSame(2, $first['result']['objects']['created']);
		$this->assertSame(1, $first['result']['objects']['invalid']);
		$this->assertTrue($this->loggedContains('target rejected o-2'), 'The reason is recorded');
		$this->assertNotNull($this->findStoredContract('o-2'), 'The failed object keeps its claimed contract');

		$second = $this->service->synchronize(synchronization: $this->synchronization());

		$this->assertSame(['o-1', 'o-3', 'o-2'], $this->writes, 'Run two writes ONLY the object that failed');
		$this->assertSame(2, $second['result']['objects']['skipped']);
		$this->assertCount(3, $this->contractStore, 'Still one contract per object');

		$this->service->synchronize(synchronization: $this->synchronization());
		$this->assertSame(['o-1', 'o-3', 'o-2'], $this->writes, 'Run three writes nothing');
	}//end testAFailingObjectDoesNotStopTheRunAndNothingIsWrittenTwice()

	/**
	 * A contract that cannot be saved after the write fails that item, with the reason, and the run goes on.
	 *
	 * @return void
	 */
	public function testAContractThatCannotBeSavedFailsTheItemWithItsReason(): void {
		$this->source([['id' => 'o-1'], ['id' => 'o-2']]);
		$this->failContractSaveFor['o-1'] = true;

		$result = $this->service->synchronize(synchronization: $this->synchronization());

		$this->assertSame(1, $result['result']['objects']['invalid']);
		$this->assertSame(1, $result['result']['objects']['created']);
		$this->assertSame(['o-1', 'o-2'], $this->writes);
		$this->assertSame([], $this->deletes, 'The written object is not deleted by the same run');
		$this->assertTrue($this->loggedContains('was written, but its synchronization contract could not be saved'));
		$this->assertTrue($this->loggedContains('database went away'));
	}//end testAContractThatCannotBeSavedFailsTheItemWithItsReason()

	/**
	 * An object another run is writing right now is skipped, not written a second time.
	 *
	 * @return void
	 */
	public function testAnObjectAnotherRunIsWritingIsSkipped(): void {
		$this->source([['id' => 'o-1'], ['id' => 'o-2']]);
		$this->onClaim['o-1'] = function (string $uuid): void {
			// The other run claimed o-1 after this run read its contract index.
			$this->contractStore[$uuid] = [
				'uuid' => $uuid,
				'synchronizationId' => self::SYNC_ID,
				'originId' => 'o-1',
				'sourceLastChecked' => (new \DateTime())->format(DATE_ATOM),
			];
		};

		$result = $this->service->synchronize(synchronization: $this->synchronization());

		$this->assertSame(['o-2'], $this->writes, 'o-1 is not written by this run');
		$this->assertSame(1, $result['result']['objects']['skipped']);
		$this->assertSame('o-1', $result['result']['conflicts'][0]['originId']);
		$this->assertTrue($this->loggedContains('held by a concurrent run'));
	}//end testAnObjectAnotherRunIsWritingIsSkipped()

	/**
	 * An unfinished claim left behind by a run that died is taken over.
	 *
	 * @return void
	 */
	public function testAStaleUnfinishedClaimIsTakenOver(): void {
		$this->source([['id' => 'o-1']]);
		$this->onClaim['o-1'] = function (string $uuid): void {
			$this->contractStore[$uuid] = [
				'uuid' => $uuid,
				'synchronizationId' => self::SYNC_ID,
				'originId' => 'o-1',
				// The dead run chose this uuid, and may already have written it.
				'targetId' => 'target-of-the-dead-run',
				'sourceLastChecked' => (new \DateTime('-2 hours'))->format(DATE_ATOM),
			];
		};

		$this->service->synchronize(synchronization: $this->synchronization());

		$this->assertSame(['o-1'], $this->writes);
		$this->assertSame(['target-of-the-dead-run'], $this->writtenTargetIds, 'The object the dead run chose is reused');
		$this->assertCount(1, $this->contractStore);
		$this->assertSame('target-of-the-dead-run', $this->contractStore[$this->contractUuid('o-1')]['targetId']);
	}//end testAStaleUnfinishedClaimIsTakenOver()

	/**
	 * A second full run of the same synchronization is refused while one holds the lock.
	 *
	 * @return void
	 */
	public function testAnOverlappingRunIsRefused(): void {
		$this->source([['id' => 'o-1']]);
		$this->lockingProvider->method('acquireLock')->willThrowException(new LockedException('integriq/synchronization-run/' . self::SYNC_ID));
		$this->callService->expects($this->never())->method('call');

		$result = $this->service->synchronize(synchronization: $this->synchronization());

		$this->assertSame(SynchronizationService::ALREADY_RUNNING, $result['message']);
		$this->assertSame([], $this->writes);
		$this->assertSame(SynchronizationService::ALREADY_RUNNING, end($this->savedRunLogs)['message'], 'The refusal leaves a run log');
	}//end testAnOverlappingRunIsRefused()

	/**
	 * A test run takes no lock: it writes nothing, so it cannot double-write.
	 *
	 * @return void
	 */
	public function testATestRunTakesNoLock(): void {
		$this->source([['id' => 'o-1']]);
		$this->lockingProvider->expects($this->never())->method('acquireLock');

		$this->service->synchronize(synchronization: $this->synchronization(), isTest: true);

		$this->assertSame([], $this->writes);
		$this->assertSame([], $this->contractStore, 'A test run claims nothing');
	}//end testATestRunTakesNoLock()

	/**
	 * A run that throws leaves a run log with the reason and releases its lock.
	 *
	 * @return void
	 */
	public function testAFailedRunLeavesARunLogAndReleasesItsLock(): void {
		$this->callService->method('call')->willThrowException(new \RuntimeException('source is down'));
		$this->lockingProvider->expects($this->once())->method('acquireLock');
		$this->lockingProvider->expects($this->once())->method('releaseLock')
			->with('integriq/synchronization-run/' . self::SYNC_ID, ILockingProvider::LOCK_EXCLUSIVE);

		try {
			$this->service->synchronize(synchronization: $this->synchronization());
			$this->fail('The run must still throw');
		} catch (\Throwable $exception) {
			$this->assertStringContainsString('source is down', $exception->getMessage());
		}

		$this->assertNotEmpty($this->savedRunLogs, 'A failed run leaves a run log');
		$this->assertStringStartsWith('Failed: ', (string)end($this->savedRunLogs)['message']);
		$this->assertStringContainsString('source is down', (string)end($this->savedRunLogs)['message']);
	}//end testAFailedRunLeavesARunLogAndReleasesItsLock()

	/**
	 * An unchanged object is skipped even when the synchronization's `updated` is in another zone.
	 *
	 * 10:00+02:00 is 08:00 UTC, before the 09:00 UTC check. Compared as strings
	 * ("10" > "09") it read as newer, and every object was written again.
	 *
	 * @return void
	 */
	public function testAnUnchangedObjectIsSkippedWhateverZoneTheSynchronizationDateIsIn(): void {
		$this->source([['id' => 'o-1', 'name' => 'One']]);
		$this->service->synchronize(synchronization: $this->synchronization());
		$this->assertSame(['o-1'], $this->writes);

		$uuid = $this->contractUuid('o-1');
		$this->contractStore[$uuid]['sourceLastChecked'] = '2026-12-07T09:00:00+00:00';
		$synchronization = array_merge($this->synchronization(), ['updated' => '2026-12-07T10:00:00+02:00']);

		$result = $this->service->synchronize(synchronization: $synchronization);

		$this->assertSame(['o-1'], $this->writes, 'Not written again');
		$this->assertSame(1, $result['result']['objects']['skipped']);
	}//end testAnUnchangedObjectIsSkippedWhateverZoneTheSynchronizationDateIsIn()
}//end class
