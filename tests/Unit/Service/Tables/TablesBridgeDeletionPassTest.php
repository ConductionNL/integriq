<?php

/**
 * The deletion pass of a `nextcloud-table` target, through deleteInvalidObjects().
 *
 * A real SynchronizationService with OpenRegister and the Tables adapter as
 * doubles: ten contracts, a source that still carries nine of them, and a
 * fetch that either completed or did not.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Tables
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.conduction.nl
 *
 * @spec openspec/specs/tables-bridge/spec.md#requirement-source-deleted-rows-are-removed-only-under-the-shared-deletion-safety-guard-req-005
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Tables;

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
 * Rows leave the table only after a complete fetch.
 */
#[CoversClass(SynchronizationService::class)]
class TablesBridgeDeletionPassTest extends TestCase {

	/**
	 * The OpenRegister object service double.
	 *
	 * @var OrObjectService&MockObject
	 */
	private $orObjectService;

	/**
	 * The Tables adapter double.
	 *
	 * @var TablesSyncAdapter&MockObject
	 */
	private $tables;

	/**
	 * The logger double.
	 *
	 * @var LoggerInterface&MockObject
	 */
	private $logger;

	/**
	 * The contracts handed to saveObject().
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $saved = [];

	/**
	 * Ten contracts, origin src-N to row-N, and the doubles.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$contracts = [];
		for ($n = 1; $n <= 10; $n++) {
			$contracts[] = ObjectServiceMockBuilder::objectEntity($this, ['synchronizationId' => 'sync-tab', 'originId' => 'src-' . $n, 'targetId' => 'row-' . $n, 'targetHash' => 'h' . $n], 'c-' . $n);
		}

		$this->orObjectService = ObjectServiceMockBuilder::make($this);
		$this->orObjectService->method('findAll')->willReturn(['results' => $contracts, 'total' => 10]);
		$this->orObjectService->method('find')->willReturnCallback(
			function (...$args) {
				$id = (string)($args['id'] ?? $args[0]);
				if ($id === 'sync-tab') {
					return ObjectServiceMockBuilder::objectEntity($this, $this->synchronization(), $id);
				}

				return ObjectServiceMockBuilder::objectEntity($this, ['location' => 'https://nc.example.test'], $id);
			}
		);
		$this->orObjectService->method('saveObject')->willReturnCallback(
			function (...$args) {
				$object = ($args['object'] ?? $args[0]);
				$this->saved[] = $object;
				return ObjectServiceMockBuilder::objectEntity($this, $object, 'saved');
			}
		);
		$this->tables = $this->createMock(TablesSyncAdapter::class);
		$this->logger = $this->createMock(LoggerInterface::class);

	}//end setUp()

	/**
	 * A real service with the Tables adapter.
	 *
	 * @return SynchronizationService
	 */
	private function service(): SynchronizationService {
		$callService = $this->createMock(CallService::class);
		$callService->method('applyConfigDot')->willReturnArgument(0);

		return new SynchronizationService(
			$callService,
			$this->createMock(MappingService::class),
			$this->createMock(ContainerInterface::class),
			$this->orObjectService,
			$this->createMock(ObjectService::class),
			$this->logger,
			$this->createMock(SynchronizationLogService::class),
			$this->createMock(IAppConfig::class),
			$this->createMock(SynchronizationApprovalGate::class),
			$this->tables
		);

	}//end service()

	/**
	 * The synchronization: a `nextcloud-table` target on table 7.
	 *
	 * @return array<string,mixed>
	 */
	private function synchronization(): array {
		return ['id' => 'sync-tab', 'targetType' => 'nextcloud-table', 'targetId' => 'tables-target', 'targetConfig' => ['tableId' => 7]];

	}//end synchronization()

	/**
	 * The nine rows the source still carries.
	 *
	 * @return array<int,string>
	 */
	private function keptRows(): array {
		return array_map(fn (int $n): string => 'row-' . $n, range(1, 9));

	}//end keptRows()

	/**
	 * After a complete fetch that returns nine of ten, only the missing row is
	 * deleted through the Tables API and its contract is unlinked (targetId and
	 * targetHash cleared), the way deleteInvalidObjects() treats every target type.
	 *
	 * @spec openspec/specs/tables-bridge/spec.md#scenario-absent-from-source-rows-are-deleted-after-a-complete-successful-fetch
	 *
	 * @return void
	 */
	public function testACompleteFetchDeletesOnlyTheMissingRow(): void {
		$this->tables->expects($this->once())->method('assertEnabled');
		$this->tables->expects($this->once())->method('deleteRow')->with($this->anything(), 'row-10')->willReturn(true);
		$this->tables->expects($this->never())->method('writeRow');

		$guardInfo = null;
		$deleted = $this->service()->deleteInvalidObjects($this->synchronization(), $this->keptRows(), false, [], true, false, $guardInfo);

		$this->assertSame(1, $deleted);
		$this->assertCount(1, $this->saved);
		$this->assertSame('src-10', $this->saved[0]['originId']);
		$this->assertNull($this->saved[0]['targetId']);
		$this->assertNull($this->saved[0]['targetHash']);
		$this->assertNotTrue(($guardInfo['guarded'] ?? false));

	}//end testACompleteFetchDeletesOnlyTheMissingRow()

	/**
	 * A fetch that failed or stopped part way deletes no row, touches no
	 * contract, and the log says the deletion was skipped for that reason.
	 *
	 * @spec openspec/specs/tables-bridge/spec.md#scenario-a-failed-or-partial-source-fetch-does-not-trigger-row-deletion
	 *
	 * @return void
	 */
	public function testAnIncompleteFetchDeletesNoRowAndLogsWhy(): void {
		$this->tables->expects($this->never())->method('deleteRow');
		$this->tables->expects($this->never())->method('writeRow');
		$this->logger->expects($this->once())->method('warning')->with(
			'deleteInvalidObjects: skipped — preceding fetch did not complete',
			['synchronizationId' => 'sync-tab']
		);

		$guardInfo = null;
		$deleted = $this->service()->deleteInvalidObjects($this->synchronization(), $this->keptRows(), false, [], false, false, $guardInfo);

		$this->assertSame(0, $deleted);
		$this->assertSame([], $this->saved);
		$this->assertTrue($guardInfo['guarded']);
		$this->assertSame('fetch_incomplete', $guardInfo['reason']);

	}//end testAnIncompleteFetchDeletesNoRowAndLogsWhy()
}
