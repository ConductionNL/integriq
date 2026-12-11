<?php

/**
 * Unit tests for the migration that creates integriq's opt-out table.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Migration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Migration;

use OCA\Integriq\Db\OptOutMapper;
use OCA\Integriq\Migration\Version2Date20261005100000;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\IColumn;
use OCP\DB\Schema\ITable;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The opt-out table is created once, with its keys and indexes.
 */
#[CoversClass(Version2Date20261005100000::class)]
class OptOutTableMigrationTest extends TestCase {

	/**
	 * A missing table is created with every column, the primary key and both indexes.
	 *
	 * @return void
	 */
	public function testMissingTableIsCreated(): void {
		$columns = [];
		$table = $this->createMock(ITable::class);
		$table->method('addColumn')->willReturnCallback(
			function (string $name, string $type, array $options) use (&$columns): IColumn {
				$columns[$name] = $options;
				return $this->createStub(IColumn::class);
			}
		);
		$table->expects($this->once())->method('setPrimaryKey')->with(['id']);
		$table->expects($this->once())->method('addUniqueIndex')->with(['dedupe_key'], 'integriq_optout_key');
		$table->expects($this->once())->method('addIndex')->with(['address'], 'integriq_optout_addr');

		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with(OptOutMapper::TABLE)->willReturn(false);
		$schema->expects($this->once())->method('createTable')->with(OptOutMapper::TABLE)->willReturn($table);

		$result = (new Version2Date20261005100000())->changeSchema(
			$this->createMock(IOutput::class),
			static fn (): ISchemaWrapper => $schema,
			[]
		);

		$this->assertSame($schema, $result);
		$this->assertSame(
			['id', 'address', 'scope', 'case_ref', 'source', 'created_at', 'dedupe_key', 'legacy_uuid'],
			array_keys($columns)
		);
		$this->assertTrue($columns['id']['autoincrement']);
		$this->assertSame(16, $columns['scope']['length']);
		$this->assertFalse($columns['legacy_uuid']['notnull']);
	}//end testMissingTableIsCreated()

	/**
	 * An existing table leaves the schema alone.
	 *
	 * @return void
	 */
	public function testExistingTableReturnsNull(): void {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturn(true);
		$schema->expects($this->never())->method('createTable');

		$this->assertNull(
			(new Version2Date20261005100000())->changeSchema(
				$this->createMock(IOutput::class),
				static fn (): ISchemaWrapper => $schema,
				[]
			)
		);
	}//end testExistingTableReturnsNull()
}//end class
