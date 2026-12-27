<?php

/**
 * A nextcloud-table target synchronization, run contract by contract.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Tables
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/tables-bridge/spec.md#requirement-nextcloud-table-as-a-synchronization-target-req-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Tables;

use OCA\Integriq\Exception\TablesPermissionDeniedException;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\Helper\FlowToken;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\Tables\TablesSyncAdapter;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Drives SynchronizationService::synchronizeContract() — the per-record step
 * of a run — over an `api` source and a `nextcloud-table` target, with the
 * Tables adapter recorded and OpenRegister's contract saves captured.
 *
 * @spec openspec/specs/tables-bridge/spec.md#requirement-nextcloud-table-as-a-synchronization-target-req-001
 */
#[CoversClass(SynchronizationService::class)]
class TablesBridgeContractRunTest extends TestCase {

	/**
	 * Every contract OpenRegister was asked to save, in order.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $saved = [];

	/**
	 * Every row write the Tables adapter received: [existingRowId, mappedObject].
	 *
	 * @var array<int,array{0:?string,1:array<string,mixed>}>
	 */
	private array $writes = [];

	/**
	 * When set, the Tables adapter refuses every row write with this exception.
	 */
	private ?\Throwable $writeRefusal = null;

	/**
	 * The three source objects of the run, keyed by their source id.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private array $sourceObjects = [
		'inv-1' => ['id' => 'inv-1', 'total' => 100],
		'inv-2' => ['id' => 'inv-2', 'total' => 250],
		'inv-3' => ['id' => 'inv-3', 'total' => 75],
	];

	/**
	 * The service under test, over a recording Tables adapter.
	 *
	 * @return SynchronizationService The service.
	 */
	private function service(): SynchronizationService {
		$orObjectService = ObjectServiceMockBuilder::make($this);
		$orObjectService->method('find')->willReturnCallback(
			fn (...$args) => ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://nc.example.test'], (string)($args['id'] ?? $args[0]))
		);
		$orObjectService->method('saveObject')->willReturnCallback(
			function (...$args) {
				$object = ($args['object'] ?? $args[0]);
				$this->saved[] = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, (string)($object['uuid'] ?? 'saved'));
			}
		);

		$tables = $this->createMock(TablesSyncAdapter::class);
		$tables->method('writeRow')->willReturnCallback(
			function (...$args): array {
				$existing = ($args['existingRowId'] ?? $args[2]);
				$this->writes[] = [$existing, ($args['mappedObject'] ?? $args[3])];
				if ($this->writeRefusal !== null) {
					throw $this->writeRefusal;
				}

				// The Tables API answers a create with the new row id.
				return ['id' => ($existing ?? (string)(100 + count($this->writes)))];
			}
		);

		$callService = $this->createMock(CallService::class);
		$callService->method('applyConfigDot')->willReturnArgument(0);

		return new SynchronizationService(
			$callService,
			$this->createMock(MappingService::class),
			$this->createMock(ContainerInterface::class),
			$orObjectService,
			$this->createMock(ObjectService::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(SynchronizationLogService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class),
			$tables
		);

	}//end service()

	/**
	 * An `api` source into a nextcloud-table target.
	 *
	 * @return array<string,mixed> The synchronization.
	 */
	private function synchronization(): array {
		return [
			'id' => 'sync-tab',
			'sourceType' => 'api',
			'sourceId' => 'invoices-api',
			'targetType' => 'nextcloud-table',
			'targetId' => 'tables-target',
			'targetConfig' => ['tableId' => 7, 'columnMapping' => [['column' => 'Amount', 'value' => 'total']]],
		];

	}//end synchronization()

	/**
	 * Run one source object through its contract.
	 *
	 * @param SynchronizationService $service  The service.
	 * @param array<string,mixed>    $contract The contract.
	 * @param array<string,mixed>    $object   The source object.
	 *
	 * @return array<string,mixed> The result of synchronizeContract().
	 */
	private function runContract(SynchronizationService $service, array $contract, array $object): array {
		$flowToken = new FlowToken(syncInputOriginal: $object);

		return $service->synchronizeContract($contract, $flowToken, $this->synchronization(), $object);

	}//end runContract()

	/**
	 * A 403 from the Tables API on the first row write propagates out of the
	 * contract step instead of being swallowed as a per-row skip, so the run
	 * driving the contracts stops at that row: the first write was the only one
	 * attempted and no contract was saved for it.
	 *
	 * @spec openspec/specs/tables-bridge/spec.md#scenario-permission-denied-on-first-write-aborts-the-run-with-no-partial-writes
	 *
	 * @return void
	 */
	public function testAPermissionDeniedFirstWriteAbortsTheRunWithNoContractSaved(): void {
		$this->writeRefusal = new TablesPermissionDeniedException('Tables refused the write to table 7 as user svc-sync', 403);
		$service = $this->service();

		$attempted = 0;
		$thrown = null;
		foreach ($this->sourceObjects as $originId => $object) {
			$attempted++;
			try {
				$this->runContract($service, ['synchronizationId' => 'sync-tab', 'originId' => $originId], $object);
			} catch (TablesPermissionDeniedException $exception) {
				$thrown = $exception;
				break;
			}
		}

		$this->assertNotNull($thrown, 'the 403 reaches the caller');
		$this->assertSame(403, $thrown->getCode());
		$this->assertStringContainsString('table 7', $thrown->getMessage());
		$this->assertSame(1, $attempted, 'the run stops at the first row');
		$this->assertCount(1, $this->writes, 'only the first row write was attempted');
		$this->assertSame([], $this->saved, 'no contract is saved for a write that failed');

	}//end testAPermissionDeniedFirstWriteAbortsTheRunWithNoContractSaved()

	/**
	 * The first run over an empty table creates three rows and persists three
	 * contracts mapping each origin id to the row id the create returned.
	 *
	 * @spec openspec/specs/tables-bridge/spec.md#scenario-first-sync-creates-rows-with-contract-originid-to-rowid-mapping
	 *
	 * @return void
	 */
	public function testAFirstRunCreatesOneRowPerObjectAndRecordsItsRowId(): void {
		$service = $this->service();
		foreach ($this->sourceObjects as $originId => $object) {
			$result = $this->runContract($service, ['synchronizationId' => 'sync-tab', 'originId' => $originId], $object);
			$this->assertSame('update', $result['resultAction']);
		}

		// Three creates: no existing row id was handed to the Tables API.
		$this->assertSame([null, null, null], array_column($this->writes, 0));
		$this->assertSame(array_values($this->sourceObjects), array_column($this->writes, 1));

		// Three contracts persisted, each origin id mapped to its new row id.
		$this->assertCount(3, $this->saved);
		$this->assertSame(
			['inv-1' => '101', 'inv-2' => '102', 'inv-3' => '103'],
			array_combine(array_column($this->saved, 'originId'), array_column($this->saved, 'targetId'))
		);
		foreach ($this->saved as $contract) {
			$this->assertNotEmpty($contract['targetHash'], 'a created row records its targetHash');
		}

	}//end testAFirstRunCreatesOneRowPerObjectAndRecordsItsRowId()

	/**
	 * A second run where only one object changed writes only that row (an
	 * update of its existing row id); the others get no write and keep their
	 * targetHash.
	 *
	 * @spec openspec/specs/tables-bridge/spec.md#scenario-re-sync-updates-only-changed-rows
	 *
	 * @return void
	 */
	public function testAReRunWritesOnlyTheChangedRow(): void {
		$service = $this->service();
		$contracts = [];
		foreach ($this->sourceObjects as $originId => $object) {
			$result = $this->runContract($service, ['synchronizationId' => 'sync-tab', 'originId' => $originId], $object);
			$contracts[$originId] = $result['contract'];
		}

		$this->writes = [];
		$this->saved = [];
		$changed = $this->sourceObjects;
		$changed['inv-2']['total'] = 300;

		$results = [];
		foreach ($changed as $originId => $object) {
			$results[$originId] = $this->runContract($service, $contracts[$originId], $object);
		}

		$this->assertSame([['102', ['id' => 'inv-2', 'total' => 300]]], $this->writes, 'only the changed row is written, as an update');
		$this->assertSame('update', $results['inv-2']['resultAction']);
		$this->assertNotSame($contracts['inv-2']['targetHash'], $results['inv-2']['contract']['targetHash']);

		foreach (['inv-1', 'inv-3'] as $unchanged) {
			$this->assertSame('skip', $results[$unchanged]['resultAction']);
			$this->assertSame($contracts[$unchanged]['targetHash'], $results[$unchanged]['contract']['targetHash']);
			$this->assertSame($contracts[$unchanged]['targetId'], $results[$unchanged]['contract']['targetId']);
		}

		$this->assertSame(['inv-2'], array_column($this->saved, 'originId'), 'only the changed contract is saved');

	}//end testAReRunWritesOnlyTheChangedRow()

	/**
	 * A row read from a nextcloud-table SOURCE that has not changed since the
	 * last run hashes to the origin hash its contract holds, and the second run
	 * writes nothing downstream for it.
	 *
	 * The rows have the shape TablesSyncAdapter::fetchAllRows() hands the engine:
	 * the row id as `id` beside the row's data keyed by column id.
	 *
	 * @spec openspec/specs/tables-bridge/spec.md#scenario-unchanged-row-content-produces-no-downstream-write
	 *
	 * @return void
	 */
	public function testAnUnchangedSourceRowIsNotWrittenAgain(): void {
		$this->assertAnUnchangedSourceObjectIsNotWrittenAgain(
			['sourceType' => 'nextcloud-table', 'sourceId' => 'tables-source', 'sourceConfig' => ['tableId' => 3]],
			[
				'11' => ['id' => '11', '7' => 'Alice', '8' => 42],
				'12' => ['id' => '12', '7' => 'Bob', '8' => 7],
			]
		);

	}//end testAnUnchangedSourceRowIsNotWrittenAgain()

	/**
	 * The same for a nextcloud-form SOURCE: a submission in the shape
	 * FormsSyncAdapter::fetchAllSubmissions() hands the engine (its id beside
	 * its answers) that has not changed hashes to its contract's origin hash
	 * and is not written again.
	 *
	 * @spec openspec/specs/nextcloud-forms-connector/spec.md#scenario-unchanged-submission-content-produces-no-downstream-write
	 *
	 * @return void
	 */
	public function testAnUnchangedSourceSubmissionIsNotWrittenAgain(): void {
		$this->assertAnUnchangedSourceObjectIsNotWrittenAgain(
			['sourceType' => 'nextcloud-form', 'sourceId' => 'forms-source', 'sourceConfig' => ['formId' => 4]],
			[
				'21' => ['id' => '21', 'formId' => 4, 'userId' => 'alice', 'answers' => [['questionId' => 1, 'text' => 'Yes']]],
				'22' => ['id' => '22', 'formId' => 4, 'userId' => 'bob', 'answers' => [['questionId' => 1, 'text' => 'No']]],
			]
		);

	}//end testAnUnchangedSourceSubmissionIsNotWrittenAgain()

	/**
	 * Run the source objects twice into the table target and assert the second
	 * run skips each one on its origin hash and writes nothing.
	 *
	 * @param array<string,mixed>               $source  The synchronization's source keys.
	 * @param array<string,array<string,mixed>> $objects The source objects by origin id.
	 *
	 * @return void
	 */
	private function assertAnUnchangedSourceObjectIsNotWrittenAgain(array $source, array $objects): void {
		$service = $this->service();
		$synchronization = array_merge($this->synchronization(), $source);

		$contracts = [];
		foreach ($objects as $originId => $object) {
			$flowToken = new FlowToken(syncInputOriginal: $object);
			$result = $service->synchronizeContract(['synchronizationId' => 'sync-tab', 'originId' => (string)$originId], $flowToken, $synchronization, $object);
			$contracts[$originId] = $result['contract'];
		}

		$this->assertCount(count($objects), $this->writes, 'the first run writes every object');
		$this->writes = [];
		$this->saved = [];

		foreach ($objects as $originId => $object) {
			$flowToken = new FlowToken(syncInputOriginal: $object);
			$result = $service->synchronizeContract($contracts[$originId], $flowToken, $synchronization, $object);
			$this->assertSame('skip', $result['resultAction'], 'an unchanged source object is skipped');
			$this->assertNotEmpty($contracts[$originId]['originHash']);
			$this->assertSame($contracts[$originId]['originHash'], $result['contract']['originHash'], 'it hashes to the hash its contract holds');
		}

		$this->assertSame([], $this->writes, 'no downstream write for an unchanged source object');
		$this->assertSame([], $this->saved, 'no contract is saved for an unchanged source object');

	}//end assertAnUnchangedSourceObjectIsNotWrittenAgain()

}//end class
