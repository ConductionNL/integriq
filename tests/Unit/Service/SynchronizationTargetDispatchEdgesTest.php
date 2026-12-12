<?php

/**
 * SynchronizationService: refusals and deletes on the Tables and database targets.
 *
 * updateTarget() dispatches on the target type. These tests take the branches
 * the run-level tests do not: a delete mutation overriding the action, a Tables
 * target without its adapter or table id, a column mapping that is not a map,
 * and a database target without a statement, with a failing write, and with a
 * delete statement.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/tables-bridge/spec.md#requirement-nextcloud-table-as-a-synchronization-target-req-001
 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-relational-database-is-a-source-with-declared-statements-req-dbsf-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use Exception;
use OCA\Integriq\Exception\TablesFeatureDisabledException;
use OCA\Integriq\Service\Adapter\DataInfra\Database\DatabaseSourceException;
use OCA\Integriq\Service\Adapter\DataInfra\DatabaseAdapter;
use OCA\Integriq\Service\CallService;
use OCA\Integriq\Service\MappingService;
use OCA\Integriq\Service\ObjectService;
use OCA\Integriq\Service\SynchronizationApprovalGate;
use OCA\Integriq\Service\SynchronizationLogService;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\Tables\TablesSyncAdapter;
use OCA\Integriq\Tests\Helpers\ObjectServiceMockBuilder;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\IAppConfig;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Tables and database target edges of updateTarget().
 */
#[CoversClass(SynchronizationService::class)]
class SynchronizationTargetDispatchEdgesTest extends TestCase {

	/**
	 * The OpenRegister object service double.
	 *
	 * @var OrObjectService&MockObject
	 */
	private $orObjectService;

	/**
	 * Services the container hands out, keyed by id.
	 *
	 * @var array<string, mixed>
	 */
	private array $containerServices = [];

	/**
	 * Set up the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->orObjectService->method('find')->willReturnCallback(
			fn (...$args) => ObjectServiceMockBuilder::objectEntity($this, ['location' => 'db://target'], (string)($args['id'] ?? $args[0]))
		);

	}//end setUp()

	/**
	 * A service, optionally with the Tables adapter.
	 *
	 * @param TablesSyncAdapter|null $tables The Tables adapter.
	 *
	 * @return SynchronizationService
	 */
	private function service(?TablesSyncAdapter $tables = null): SynchronizationService {
		$container = $this->createMock(ContainerInterface::class);
		$container->method('get')->willReturnCallback(
			fn (string $id) => ($this->containerServices[$id] ?? null)
		);

		return new SynchronizationService(
			$this->createMock(CallService::class),
			$this->createMock(MappingService::class),
			$container,
			$this->orObjectService,
			$this->createMock(ObjectService::class),
			$this->createMock(LoggerInterface::class),
			$this->createMock(SynchronizationLogService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class),
			$tables
		);

	}//end service()

	/**
	 * A table synchronization.
	 *
	 * @param array $targetConfig The target configuration.
	 *
	 * @return array
	 */
	private function tableSync(array $targetConfig): array {
		return ['id' => 'sync-tab', 'targetType' => 'nextcloud-table', 'targetId' => 'tables-target', 'targetConfig' => $targetConfig];

	}//end tableSync()

	/**
	 * A delete mutation deletes the row even when the action says save.
	 *
	 * @return void
	 */
	public function testDeleteMutationDeletesTheRow(): void {
		$tables = $this->createMock(TablesSyncAdapter::class);
		$tables->expects($this->once())->method('deleteRow')->with($this->anything(), 'row-7')->willReturn(true);
		$tables->expects($this->never())->method('writeRow');

		$target = ['a' => 1];
		$contract = $this->service($tables)->updateTarget(
			['targetId' => 'row-7', 'targetHash' => 'h'],
			$target,
			'save',
			'delete',
			null,
			$this->tableSync(['tableId' => 4])
		);

		$this->assertNull($contract['targetId']);
		$this->assertNull($contract['targetHash']);

	}//end testDeleteMutationDeletesTheRow()

	/**
	 * Without the Tables adapter a table target is refused.
	 *
	 * @return void
	 */
	public function testTableTargetWithoutAdapterIsRefused(): void {
		$this->expectException(TablesFeatureDisabledException::class);

		$target = [];
		$this->service()->updateTarget([], $target, 'save', null, null, $this->tableSync(['tableId' => 4]));

	}//end testTableTargetWithoutAdapterIsRefused()

	/**
	 * A table target without a table id is refused before anything is written.
	 *
	 * @return void
	 */
	public function testTableTargetWithoutTableIdIsRefused(): void {
		$tables = $this->createMock(TablesSyncAdapter::class);
		$tables->expects($this->never())->method('writeRow');
		$this->expectExceptionMessage('nextcloud-table target is missing a required targetConfig.tableId');

		$target = [];
		$this->service($tables)->updateTarget([], $target, 'save', null, null, $this->tableSync([]));

	}//end testTableTargetWithoutTableIdIsRefused()

	/**
	 * A column mapping that is not a map is ignored, and the written row id is recorded.
	 *
	 * @return void
	 */
	public function testNonArrayColumnMappingIsIgnored(): void {
		$tables = $this->createMock(TablesSyncAdapter::class);
		$tables->expects($this->once())->method('writeRow')->with(
			$this->anything(),
			4,
			null,
			['title' => 'T'],
			[]
		)->willReturn(['id' => 'row-new']);

		$target = ['title' => 'T'];
		$contract = $this->service($tables)->updateTarget([], $target, 'save', null, null, $this->tableSync(['tableId' => 4, 'columnMapping' => 'title']));

		$this->assertSame('row-new', $contract['targetId']);
		$this->assertSame(md5(serialize(['title' => 'T'])), $contract['targetHash']);

	}//end testNonArrayColumnMappingIsIgnored()

	/**
	 * A database synchronization.
	 *
	 * @param array $targetConfig The target configuration.
	 *
	 * @return array
	 */
	private function databaseSync(array $targetConfig): array {
		return ['id' => 'sync-db', 'targetType' => 'database', 'targetId' => 'db-target', 'targetConfig' => $targetConfig];

	}//end databaseSync()

	/**
	 * A database target without a write statement is refused.
	 *
	 * @return void
	 */
	public function testDatabaseTargetWithoutStatementIsRefused(): void {
		$this->expectExceptionMessage('A database target needs targetConfig.statement, the write statement to run.');

		$target = ['a' => 1];
		$this->service()->updateTarget([], $target, 'save', null, null, $this->databaseSync([]));

	}//end testDatabaseTargetWithoutStatementIsRefused()

	/**
	 * A failing database write is rethrown with the target named, keeping the cause.
	 *
	 * @return void
	 */
	public function testFailingDatabaseWriteIsWrapped(): void {
		$cause = new DatabaseSourceException('constraint violated');
		$adapter = $this->createMock(DatabaseAdapter::class);
		$adapter->method('write')->willThrowException($cause);
		$this->containerServices[DatabaseAdapter::class] = $adapter;

		$target = ['a' => 1];
		try {
			$this->service()->updateTarget(['targetId' => 9], $target, 'save', null, null, $this->databaseSync(['statement' => 'upsert']));
			$this->fail('The write failure was swallowed.');
		} catch (Exception $exception) {
			$this->assertSame('The database target could not be written: constraint violated', $exception->getMessage());
			$this->assertSame($cause, $exception->getPrevious());
		}

	}//end testFailingDatabaseWriteIsWrapped()

	/**
	 * A delete runs the delete statement with the target id and clears the contract's target.
	 *
	 * @return void
	 */
	public function testDatabaseDeleteRunsTheDeleteStatement(): void {
		$adapter = $this->createMock(DatabaseAdapter::class);
		$adapter->expects($this->once())->method('write')->with(
			['location' => 'db://target'],
			'remove',
			['targetId' => 9]
		)->willReturn([]);
		$this->containerServices[DatabaseAdapter::class] = $adapter;

		$target = [];
		$contract = $this->service()->updateTarget(
			['targetId' => 9, 'targetHash' => 'h'],
			$target,
			'delete',
			null,
			null,
			$this->databaseSync(['statement' => 'upsert', 'deleteStatement' => ' remove '])
		);

		$this->assertNull($contract['targetId']);
		$this->assertNull($contract['targetHash']);

	}//end testDatabaseDeleteRunsTheDeleteStatement()
}//end class
