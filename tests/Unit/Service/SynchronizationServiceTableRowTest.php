<?php

/**
 * SynchronizationService: the Nextcloud Tables target helpers (table id, row delete).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/tables-bridge/spec.md
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use Exception;
use OCA\Integriq\Service\SynchronizationService;
use OCA\Integriq\Service\Tables\TablesSyncAdapter;
use OCA\OpenRegister\Db\ObjectEntity;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;

/**
 * Pins the table id check and the row delete of the nextcloud-table target.
 */
class SynchronizationServiceTableRowTest extends TestCase
{
	/**
	 * A service without constructor, holding the given adapter.
	 *
	 * @param TablesSyncAdapter $adapter The adapter double.
	 *
	 * @return SynchronizationService
	 */
	private function service(TablesSyncAdapter $adapter): SynchronizationService {
		$service = (new ReflectionClass(SynchronizationService::class))->newInstanceWithoutConstructor();
		(function () use ($adapter): void {
			$this->tablesSyncAdapter = $adapter;
		})->call($service);

		return $service;
	}//end service()

	/**
	 * Invoke a private method.
	 *
	 * @param SynchronizationService $service The subject.
	 * @param string                 $name    The method.
	 * @param array                  $args    The arguments.
	 *
	 * @return mixed
	 */
	private function call(SynchronizationService $service, string $name, array $args): mixed {
		return (new ReflectionMethod(SynchronizationService::class, $name))->invokeArgs($service, $args);
	}//end call()

	/**
	 * The row is deleted and the contract loses its target; without a target nothing is deleted.
	 *
	 * @return void
	 */
	public function testDeletingARowClearsTheContractTarget(): void {
		$target = $this->createMock(ObjectEntity::class);
		$adapter = $this->createMock(TablesSyncAdapter::class);
		$adapter->expects($this->once())->method('deleteRow')->with($target, '42');
		$service = $this->service($adapter);

		$result = $this->call($service, 'deleteTableRow', [['targetId' => 42, 'targetHash' => 'h', 'originId' => 'o'], $target]);
		$this->assertSame(['targetId' => null, 'targetHash' => null, 'originId' => 'o'], $result);

		$untouched = $this->createMock(TablesSyncAdapter::class);
		$untouched->expects($this->never())->method('deleteRow');
		$result = $this->call($this->service($untouched), 'deleteTableRow', [['originId' => 'o'], $target]);
		$this->assertSame(['originId' => 'o', 'targetId' => null, 'targetHash' => null], $result);
	}//end testDeletingARowClearsTheContractTarget()

	/**
	 * A positive table id is returned; a missing or non-positive one is refused.
	 *
	 * @return void
	 */
	public function testTheTableIdMustBePositive(): void {
		$service = $this->service($this->createMock(TablesSyncAdapter::class));

		$this->assertSame(7, $this->call($service, 'requireTableId', [['tableId' => '7']]));

		foreach ([[], ['tableId' => 0], ['tableId' => -3]] as $config) {
			try {
				$this->call($service, 'requireTableId', [$config]);
				$this->fail('A table id that is not positive must be refused.');
			} catch (Exception $exception) {
				$this->assertStringContainsString('tableId', $exception->getMessage());
			}
		}
	}//end testTheTableIdMustBePositive()
}//end class
