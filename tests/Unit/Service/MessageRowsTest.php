<?php

/**
 * Unit tests for MessageRows.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/specs/rod-adapter/spec.md#scenario-one-failing-retry-does-not-abort-the-sweep
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCA\Integriq\Service\MessageRows;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * @covers \OCA\Integriq\Service\MessageRows
 *
 * @spec openspec/specs/rod-adapter/spec.md#scenario-one-failing-retry-does-not-abort-the-sweep
 */
final class MessageRowsTest extends TestCase {

	/**
	 * The object service every test reads through.
	 *
	 * @var ObjectService&MockObject
	 */
	private ObjectService $objects;

	/**
	 * The rows under test, bound to one register and schema.
	 *
	 * @var MessageRows
	 */
	private MessageRows $rows;

	/**
	 * Build the rows over a mocked object service.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->objects = $this->createMock(ObjectService::class);
		$this->rows    = new MessageRows($this->objects, 'rod', 'message');
	}//end setUp()

	/**
	 * All rows are read without RBAC, with the register and schema in front of the filters.
	 *
	 * @return void
	 */
	public function testAllReadsTheRegisterAndSchemaWithoutRbac(): void {
		$this->objects->expects($this->once())
			->method('findAll')
			->with(['filters' => ['register' => 'rod', 'schema' => 'message', 'status' => 'failed']], false)
			->willReturn(['results' => ['a', 'b']]);

		$this->assertSame(['a', 'b'], $this->rows->all(['status' => 'failed']));
	}//end testAllReadsTheRegisterAndSchemaWithoutRbac()

	/**
	 * A result that is not wrapped in `results` is the rows themselves.
	 *
	 * @return void
	 */
	public function testAllAcceptsAnUnwrappedResult(): void {
		$this->objects->method('findAll')->willReturn(['x', 'y']);

		$this->assertSame(['x', 'y'], $this->rows->all([]));
	}//end testAllAcceptsAnUnwrappedResult()

	/**
	 * The first row is read with a limit of one and returned as is.
	 *
	 * @return void
	 */
	public function testFirstReadsOneRowAndReturnsIt(): void {
		$row = $this->createMock(ObjectEntity::class);
		$this->objects->expects($this->once())
			->method('findAll')
			->with(['filters' => ['register' => 'rod', 'schema' => 'message', 'kenmerk' => 'K-1'], 'limit' => 1], false)
			->willReturn(['results' => [$row]]);

		$this->assertSame($row, $this->rows->first(['kenmerk' => 'K-1']));
	}//end testFirstReadsOneRowAndReturnsIt()

	/**
	 * No matching row gives null.
	 *
	 * @return void
	 */
	public function testFirstIsNullWithoutARow(): void {
		$this->objects->method('findAll')->willReturn(['results' => []]);

		$this->assertNull($this->rows->first(['kenmerk' => 'none']));
	}//end testFirstIsNullWithoutARow()

	/**
	 * A caller's filter cannot move the read to another register or schema.
	 *
	 * @return void
	 */
	public function testTheTargetCannotBeOverriddenByAFilter(): void {
		$this->objects->expects($this->once())
			->method('findAll')
			->with(['filters' => ['register' => 'rod', 'schema' => 'message']], false)
			->willReturn(['results' => []]);

		$this->rows->all(['register' => 'other', 'schema' => 'other']);
	}//end testTheTargetCannotBeOverriddenByAFilter()
}//end class
