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
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationContractService;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Exception\ObjectExistsException;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\IAppConfig;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * Contract first and per-object isolation.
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
	 * The source object the run reads.
	 *
	 * @var array<string, mixed>
	 */
	private array $sourceEntity = ['location' => 'https://example.test', 'enabled' => true];

	/**
	 * Stored mappings by id, each its definition and when it was last edited.
	 *
	 * @var array<string, array{definition: array, updated: \DateTime}>
	 */
	private array $mappings = [];

	/**
	 * The target objects handed to each write, in order.
	 *
	 * @var array<int, array>
	 */
	private array $writtenObjects = [];

	/**
	 * The mapping service double.
	 *
	 * @var MappingService&\PHPUnit\Framework\MockObject\MockObject
	 */
	private MappingService $mappingService;

	/**
	 * How many contract saves succeeded.
	 *
	 * @var integer
	 */
	private int $contractSaves = 0;

	/**
	 * How many claims (saves that fail if the contract exists) were made.
	 *
	 * @var int
	 */
	private int $claims = 0;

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
	 * Rule objects the object service answers for schema `rule`, by id.
	 *
	 * @var array<string, array>
	 */
	private array $rules = [];

	/**
	 * The organisation of whoever runs the synchronization; null for a cron run.
	 * Contract rows are stamped with it, and a tenant-filtered read only sees
	 * rows of the active organisation, as OpenRegister's multitenancy filter does.
	 *
	 * @var string|null
	 */
	private ?string $activeOrganisation = null;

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
		$this->mappingService = $this->createMock(MappingService::class);
		// Like OpenRegister's engine for a plain rename: each output key reads its input key.
		$this->mappingService->method('executeMapping')->willReturnCallback(
			static function ($mapping, array $input): array {
				$output = [];
				foreach ((array)($mapping->getObject()['mapping'] ?? []) as $outputKey => $inputKey) {
					$output[$outputKey] = ($input[$inputKey] ?? null);
				}

				return $output;
			}
		);

		$this->orObjectService->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options = new ObjectSaveOptions(), ...$rest) {
				$schema = $options->target->schema;
				$uuid = $options->uuid;
				$failIfExists = ($options->policy->failIfExists ?? false);
				if ($schema !== 'synchronization_contract') {
					return ObjectServiceMockBuilder::objectEntity($this, is_array($object) ? $object : [], (string)($uuid ?? 'saved'));
				}

				$key = (string)($uuid ?? ($object['uuid'] ?? ''));
				$originId = (string)($object['originId'] ?? '');

				if ($failIfExists === true) {
					$this->claims++;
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
				$object['@organisation'] = ($this->contractStore[$key]['@organisation'] ?? $this->activeOrganisation);
				$this->contractStore[$key] = $object;
				$this->contractSaves++;

				return ObjectServiceMockBuilder::objectEntity($this, $object, $key);
			}
		);

		$this->orObjectService->method('find')->willReturnCallback(
			fn ($id, ?ObjectFindOptions $options = null, ...$rest) => $this->findStored(id: $id, options: $options, rest: $rest)
		);

		$this->orObjectService->method('findAll')->willReturnCallback(
			function (array $config = [], ...$rest) {
				$filters = ($config['filters'] ?? []);
				if (($filters['schema'] ?? null) !== 'synchronization_contract') {
					return ['results' => [], 'total' => 0];
				}

				$matches = [];
				foreach ($this->contractStore as $uuid => $payload) {
					if ($this->hiddenByTenant($payload, ($rest['_multitenancy'] ?? ($rest[1] ?? true))) === true) {
						continue;
					}

					if (isset($filters['originId']) === true
						&& in_array(($payload['originId'] ?? null), (array)$filters['originId'], true) === false
					) {
						continue;
					}

					if (isset($filters['synchronizationId']) === true
						&& ($payload['synchronizationId'] ?? null) !== $filters['synchronizationId']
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

		$contractService = new SynchronizationContractService($this->orObjectService);
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id) => match ($id) {
				SynchronizationContractService::class => $contractService,
				default => null,
			}
		);

		$appConfig = $this->createMock(IAppConfig::class);
		$appConfig->method('hasKey')->willReturn(false);

		$logOrService = ObjectServiceMockBuilder::make($this);
		$logOrService->method('saveObject')->willReturnCallback(fn ($object, ...$rest) => ObjectServiceMockBuilder::objectEntity($this, $object, 'run-log'));
		$logService = new SynchronizationLogService($logOrService, $this->createMock(\OCP\IUserSession::class), $this->createMock(\OCP\ISession::class));

		$this->service = $this->getMockBuilder(SynchronizationService::class)
			->setConstructorArgs(
				[
					$this->callService,
					$this->mappingService,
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
				// PHPUnit hands the arguments over positionally: action is the third.
				$action = ($rest['action'] ?? ($rest[1] ?? 'save'));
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
				$this->writtenObjects[] = (array)($rest[0] ?? []);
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
	 * Whether OpenRegister's multitenancy filter hides a contract row from this read.
	 *
	 * @param array $payload The contract row.
	 * @param mixed $multitenancy The read's `_multitenancy` flag.
	 *
	 * @return bool
	 */
	private function hiddenByTenant(array $payload, mixed $multitenancy): bool {
		if ($multitenancy !== true) {
			return false;
		}

		return ($payload['@organisation'] ?? null) !== $this->activeOrganisation;
	}//end hiddenByTenant()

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
	 * What the object service's find() answers: a stored contract, a rule, or the default source.
	 *
	 * @param mixed                  $id      The object id.
	 * @param ObjectFindOptions|null $options The find options.
	 * @param array                  $rest    The remaining arguments.
	 *
	 * @return mixed
	 */
	private function findStored($id, ?ObjectFindOptions $options, array $rest) {
		if ($options?->schema === 'synchronization_contract') {
			if (isset($this->contractStore[(string)$id]) === false
				|| $this->hiddenByTenant($this->contractStore[(string)$id], ($rest['_multitenancy'] ?? ($rest[1] ?? true))) === true
			) {
				throw new DoesNotExistException('not found');
			}

			return ObjectServiceMockBuilder::objectEntity($this, $this->contractStore[(string)$id], (string)$id);
		}

		if ($options?->schema === 'mapping' && isset($this->mappings[(string)$id]) === true) {
			$mapping = ObjectServiceMockBuilder::objectEntity($this, $this->mappings[(string)$id]['definition'], (string)$id);
			$mapping->setUpdated($this->mappings[(string)$id]['updated']);

			return $mapping;
		}

		if ($options?->schema === 'rule' && isset($this->rules[(string)$id]) === true) {
			return ObjectServiceMockBuilder::objectEntity($this, $this->rules[(string)$id], (string)$id);
		}

		return ObjectServiceMockBuilder::objectEntity($this, $this->sourceEntity, 'source-1');
	}//end findStored()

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
	 * The happy path claims the contract once before the write, updates that
	 * same row after it, and leaves exactly one contract row for the origin id.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-the-happy-path-still-writes-exactly-one-contract-row
	 */
	public function testTheHappyPathClaimsOnceAndUpdatesTheSameRowAfterTheWrite(): void {
		$this->source([['id' => 'o-1', 'name' => 'One']]);

		$this->service->synchronize(synchronization: $this->synchronization());

		$this->assertSame(['o-1'], $this->writes, 'the object is written once');
		$this->assertSame(1, $this->claims, 'the contract is claimed once');
		$this->assertArrayNotHasKey('originHash', $this->contractAtWrite['o-1'], 'the claim is not yet updated when the write starts');
		$this->assertGreaterThan($this->claims, $this->contractSaves, 'the contract is saved again after the write');

		$rows = array_filter($this->contractStore, fn (array $row) => ($row['originId'] ?? null) === 'o-1' && ($row['synchronizationId'] ?? null) === self::SYNC_ID);
		$this->assertCount(1, $rows, 'exactly one contract row for (synchronizationId, originId)');
		$row = reset($rows);
		$this->assertSame($this->contractUuid('o-1'), $row['uuid'], 'the update lands on the claimed row');
		$this->assertNotEmpty($row['originHash'] ?? null, 'the row is updated after the write');
		$this->assertSame($this->writtenTargetIds[0], $row['targetId']);
	}//end testTheHappyPathClaimsOnceAndUpdatesTheSameRowAfterTheWrite()

	/**
	 * An object whose hash matches its contract is skipped before the target
	 * write, and the skip writes no contract.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-an-unchanged-object-still-skips-without-writing-a-contract
	 */
	public function testAnUnchangedObjectSkipsWithoutWritingAContract(): void {
		$this->source([['id' => 'o-1', 'name' => 'One']]);
		$this->service->synchronize(synchronization: $this->synchronization());
		$this->assertSame(['o-1'], $this->writes);
		$savesAfterFirstRun = $this->contractSaves;
		$contractAfterFirstRun = $this->contractStore;
		$this->assertGreaterThan(0, $savesAfterFirstRun);

		$this->service->synchronize(synchronization: $this->synchronization());

		$this->assertSame(['o-1'], $this->writes, 'The unchanged object is not written again');
		$this->assertSame($savesAfterFirstRun, $this->contractSaves, 'The skip writes no contract');
		$this->assertSame($contractAfterFirstRun, $this->contractStore);
	}//end testAnUnchangedObjectSkipsWithoutWritingAContract()

	/**
	 * An `after` rule that throws for an object (here an unsupported rule
	 * type) leaves the target written and its contract kept, so the next run
	 * matches that contract and no second object appears.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-a-failure-in-the-after-rules-does-not-lose-the-mapping
	 */
	public function testAFailingAfterRuleKeepsTheWrittenTargetAndItsContract(): void {
		$this->rules['rule-after'] = ['name' => 'Fetch the file', 'type' => 'no-such-rule', 'timing' => 'after', 'order' => 1];
		$this->source([['id' => 'o-1', 'v' => 1]]);
		$synchronization = $this->synchronization() + ['actions' => ['rule-after']];

		$first = $this->service->synchronize(synchronization: $synchronization);

		$this->assertCount(1, $this->writtenTargetIds, 'The target is written');
		$contract = $this->findStoredContract('o-1');
		$this->assertNotNull($contract, 'The contract is kept');
		$this->assertSame($this->writtenTargetIds[0], $contract['targetId'], 'It carries the originId -> targetId mapping');
		$this->assertTrue($this->loggedContains('Unsupported rule type: no-such-rule'), 'The reason is logged');

		$this->service->synchronize(synchronization: $synchronization);

		$this->assertSame(['o-1'], $this->writes, 'Run two matches the kept contract and writes nothing twice');
		$this->assertCount(1, $this->contractStore, 'No second contract, no second object');
		$this->assertSame(1, $first['result']['objects']['invalid'], 'The item is reported as invalid');
		$this->assertSame(0, $first['result']['objects']['created']);
	}//end testAFailingAfterRuleKeepsTheWrittenTargetAndItsContract()

	/**
	 * After a failing `after` rule, a changed source object on the next run
	 * updates the target the kept contract names instead of creating another.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-a-failure-in-the-after-rules-does-not-lose-the-mapping
	 */
	public function testAfterAFailingAfterRuleTheNextRunUpdatesTheSameTarget(): void {
		$this->rules['rule-after'] = ['name' => 'Fetch the file', 'type' => 'no-such-rule', 'timing' => 'after', 'order' => 1];
		$objects = [['id' => 'o-1', 'v' => 1]];
		$page = 0;
		$this->callService->method('call')->willReturnCallback(
			function (...$args) use (&$page, &$objects) {
				$page++;
				$items = (($page % 2) === 1) ? $objects : [];

				return ObjectServiceMockBuilder::objectEntity(
					$this,
					['response' => ['statusCode' => 200, 'body' => json_encode(['items' => $items]), 'encoding' => 'UTF-8', 'headers' => []]],
					'call-' . $page
				);
			}
		);
		$synchronization = $this->synchronization() + ['actions' => ['rule-after']];

		$this->service->synchronize(synchronization: $synchronization);
		$objects = [['id' => 'o-1', 'v' => 2]];
		$this->service->synchronize(synchronization: $synchronization);

		$this->assertSame(['o-1', 'o-1'], $this->writes, 'Run two writes the changed object again');
		$this->assertCount(2, $this->writtenTargetIds);
		$this->assertSame($this->writtenTargetIds[0], $this->writtenTargetIds[1], 'Run two updates the same target object');
		$this->assertCount(1, $this->contractStore, 'No second contract, no second target object');
	}//end testAfterAFailingAfterRuleTheNextRunUpdatesTheSameTarget()

	/**
	 * A mock source whose canned answer loses a record still ends in a complete
	 * fetch, so the run's disappearance pass (here the default delete) removes it.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/source-management/spec.md#scenario-a-mock-source-that-stopped-carrying-a-record
	 */
	public function testAMockSourceThatStopsCarryingARecordAppliesTheDisappearancePolicy(): void {
		$this->callService->expects($this->never())->method('call');
		$records = [['id' => 'o-1'], ['id' => 'o-2'], ['id' => 'o-3'], ['id' => 'o-4'], ['id' => 'o-5']];
		$this->sourceEntity['configuration'] = ['mock' => true, 'mockResponse' => ['items' => $records]];

		$synchronization = $this->synchronization();
		$synchronization['sourceConfig']['deletionRatioThreshold'] = 0.5;

		$first = $this->service->synchronize(synchronization: $synchronization);
		$this->sourceEntity['configuration']['mockResponse'] = ['items' => array_slice($records, 1)];
		$second = $this->service->synchronize(synchronization: $synchronization);

		$this->assertSame(['o-1', 'o-2', 'o-3', 'o-4', 'o-5'], $this->writes, 'The records are written from the canned answer');
		$this->assertSame(5, $first['result']['objects']['created']);
		$this->assertSame(['o-1'], $this->deletes, 'The record the source no longer carries is removed');
		$this->assertSame(1, $second['result']['objects']['deleted']);
		$this->assertSame(0, $second['result']['objects']['invalid'], 'The shorter fetch is complete, not failed');
	}//end testAMockSourceThatStopsCarryingARecordAppliesTheDisappearancePolicy()

	/**
	 * A renamed output field in the synchronization's mapping is written by the
	 * next run: the edit makes every contract stale, so no object is skipped.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/mapping-and-search/spec.md#scenario-a-synchronization-and-a-flow-share-a-mapping
	 */
	public function testARenamedMappingFieldIsWrittenByTheNextRun(): void {
		$this->mappings['map-1'] = ['definition' => ['mapping' => ['name' => 'naam']], 'updated' => new \DateTime('-1 day')];
		$this->source([['id' => 'o-1', 'naam' => 'De Vries']]);
		$synchronization = $this->synchronization() + ['sourceTargetMapping' => 'map-1'];

		$this->service->synchronize(synchronization: $synchronization);
		$this->mappings['map-1'] = ['definition' => ['mapping' => ['fullName' => 'naam']], 'updated' => new \DateTime('+1 minute')];
		$this->service->synchronize(synchronization: $synchronization);

		$this->assertSame(['o-1', 'o-1'], $this->writes, 'The edited mapping makes run two write the object again');
		$this->assertSame(['name' => 'De Vries'], $this->writtenObjects[0]);
		$this->assertSame(['fullName' => 'De Vries'], $this->writtenObjects[1], 'Run two writes the new field name');
		$this->assertSame($this->writtenTargetIds[0], $this->writtenTargetIds[1], 'To the same target');
	}//end testARenamedMappingFieldIsWrittenByTheNextRun()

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
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-a-contract-that-cannot-be-saved-fails-the-item-not-the-run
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
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-a-concurrently-claimed-object-is-skipped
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
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-a-concurrently-claimed-object-is-skipped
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
	 * Contracts a manual run wrote inside an organisation are found by a cron run that
	 * has no active organisation: the second run matches them and writes nothing again.
	 * Were contract lookups tenant-filtered, the cron run would see no contract and
	 * write every object a second time.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#scenario-a-cron-run-finds-the-contracts-a-manual-run-wrote
	 */
	public function testACronRunFindsTheContractsAManualRunWrote(): void {
		$this->source([['id' => 'o-1', 'name' => 'One'], ['id' => 'o-2', 'name' => 'Two']]);

		$this->activeOrganisation = 'org-manual';
		$this->service->synchronize(synchronization: $this->synchronization());
		$this->assertSame(['o-1', 'o-2'], $this->writes);
		foreach ($this->contractStore as $row) {
			$this->assertSame('org-manual', $row['@organisation'], 'the manual run wrote its contracts in its organisation');
		}

		$claimsAfterManualRun = $this->claims;

		$this->activeOrganisation = null;
		$cron = $this->service->synchronize(synchronization: $this->synchronization());

		$this->assertSame(['o-1', 'o-2'], $this->writes, 'the cron run writes no object again');
		$this->assertSame(2, $cron['result']['objects']['skipped'], 'the cron run matched both contracts');
		$this->assertSame(0, $cron['result']['objects']['created']);
		$this->assertCount(2, $this->contractStore, 'still one contract per object');
		$this->assertSame($claimsAfterManualRun, $this->claims, 'the cron run finds the contracts, it does not try to claim them anew');
		$this->assertFalse($this->loggedContains('held by a concurrent run'), 'the skip is a match, not a clash with an unseen claim');
	}//end testACronRunFindsTheContractsAManualRunWrote()
}//end class
