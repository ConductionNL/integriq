<?php

/**
 * Tests for the migration that creates the opt-out log and the short link table.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\Migration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Migration;

use OCA\Integriq\Db\OptOutLogMapper;
use OCA\Integriq\Db\UnsubscribeShortLinkMapper;
use OCA\Integriq\Migration\Version2Date20261006110000;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\IColumn;
use OCP\DB\Schema\ITable;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Only missing tables are created, and an unchanged schema returns null.
 */
#[CoversClass(\OCA\Integriq\Migration\Version2Date20261006110000::class)]
class OptOutLogTablesMigrationTest extends TestCase {

	/**
	 * Both tables missing: both are created with their keys and indexes.
	 *
	 * @return void
	 */
	public function testBothMissingTablesAreCreated(): void {
		$columns = [];
		$log = $this->table(columns: $columns, table: 'log');
		$log->expects($this->once())->method('setPrimaryKey')->with(['id']);
		$log->expects($this->exactly(count: 2))->method('addIndex')->willReturnCallback(
			function (array $cols, ?string $name) use ($log): ITable {
				$this->assertContains(needle: [$cols, $name], haystack: [[['at'], 'integriq_optlog_at'], [['correlation_id'], 'integriq_optlog_corr']]);
				return $log;
			}
		);
		$short = $this->table(columns: $columns, table: 'short');
		$short->expects($this->once())->method('setPrimaryKey')->with(['id']);
		$short->expects($this->once())->method('addUniqueIndex')->with(['short_id'], 'integriq_unsub_short');

		$schema = $this->createMock(originalClassName: ISchemaWrapper::class);
		$schema->method('hasTable')->willReturn(false);
		$schema->expects($this->exactly(count: 2))->method('createTable')->willReturnCallback(
			static fn (string $name): ITable => match ($name) {
				OptOutLogMapper::TABLE            => $log,
				UnsubscribeShortLinkMapper::TABLE => $short,
			}
		);

		$result = (new Version2Date20261006110000())->changeSchema(
			$this->createMock(originalClassName: IOutput::class),
			static fn (): ISchemaWrapper => $schema,
			[]
		);

		$this->assertSame(expected: $schema, actual: $result);
		$this->assertSame(
			expected: ['id', 'at', 'kind', 'address', 'category', 'channel', 'source_app', 'correlation_id', 'detail'],
			actual: $columns['log']
		);
		$this->assertSame(expected: ['id', 'short_id', 'token', 'expires_at', 'created_at'], actual: $columns['short']);

	}//end testBothMissingTablesAreCreated()

	/**
	 * Only the short link table missing: only that one is created.
	 *
	 * @return void
	 */
	public function testOnlyTheMissingTableIsCreated(): void {
		$columns = [];
		$short = $this->table(columns: $columns, table: 'short');
		$schema = $this->createMock(originalClassName: ISchemaWrapper::class);
		$schema->method('hasTable')->willReturnCallback(
			static fn (string $name): bool => $name === OptOutLogMapper::TABLE
		);
		$schema->expects($this->once())->method('createTable')
			->with(UnsubscribeShortLinkMapper::TABLE)->willReturn($short);

		$result = (new Version2Date20261006110000())->changeSchema(
			$this->createMock(originalClassName: IOutput::class),
			static fn (): ISchemaWrapper => $schema,
			[]
		);

		$this->assertSame(expected: $schema, actual: $result);
		$this->assertArrayNotHasKey(key: 'log', array: $columns);

	}//end testOnlyTheMissingTableIsCreated()

	/**
	 * Both tables present: nothing is created and null comes back.
	 *
	 * @return void
	 */
	public function testAnUpToDateSchemaReturnsNull(): void {
		$schema = $this->createMock(originalClassName: ISchemaWrapper::class);
		$schema->method('hasTable')->willReturn(true);
		$schema->expects($this->never())->method('createTable');

		$this->assertNull(
			actual: (new Version2Date20261006110000())->changeSchema(
				$this->createMock(originalClassName: IOutput::class),
				static fn (): ISchemaWrapper => $schema,
				[]
			)
		);

	}//end testAnUpToDateSchemaReturnsNull()

	/**
	 * A table mock that records the names of the columns added to it.
	 *
	 * @param array<string, list<string>> $columns Recorded columns per table, by reference.
	 * @param string                      $table   The key to record under.
	 *
	 * @return ITable&\PHPUnit\Framework\MockObject\MockObject
	 */
	private function table(array &$columns, string $table): ITable {
		$mock = $this->createMock(originalClassName: ITable::class);
		$column = $this->createMock(originalClassName: IColumn::class);
		$mock->method('addColumn')->willReturnCallback(
			static function (string $name) use (&$columns, $table, $column): IColumn {
				$columns[$table][] = $name;
				return $column;
			}
		);

		return $mock;

	}//end table()

}//end class
