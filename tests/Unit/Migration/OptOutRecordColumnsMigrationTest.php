<?php

/**
 * Unit tests for Version2Date20261006100000: the opt-out record columns.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Migration
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Migration;

use OCA\Integriq\Migration\Version2Date20261006100000;
use OCP\DB\ISchemaWrapper;
use OCP\DB\Schema\IColumn;
use OCP\DB\Schema\ITable;
use OCP\Migration\IOutput;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(\OCA\Integriq\Migration\Version2Date20261006100000::class)]
class OptOutRecordColumnsMigrationTest extends TestCase {

	/**
	 * Run the step over a schema.
	 *
	 * @param ISchemaWrapper $schema The schema.
	 *
	 * @return ISchemaWrapper|null
	 */
	private function migrate(ISchemaWrapper $schema): ?ISchemaWrapper {
		return (new Version2Date20261006100000())->changeSchema($this->createMock(IOutput::class), static fn () => $schema, []);
	}//end migrate()

	/**
	 * A schema holding the opt-out table.
	 *
	 * @param ITable $table The table.
	 *
	 * @return ISchemaWrapper
	 */
	private function schemaWith(ITable $table): ISchemaWrapper {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->with('integriq_opt_outs')->willReturn(true);
		$schema->method('getTable')->with('integriq_opt_outs')->willReturn($table);
		return $schema;
	}//end schemaWith()

	/**
	 * Without the opt-out table nothing changes.
	 *
	 * @return void
	 */
	public function testNoTableNoChange(): void {
		$schema = $this->createMock(ISchemaWrapper::class);
		$schema->method('hasTable')->willReturn(false);
		$schema->expects($this->never())->method('getTable');

		$this->assertNull($this->migrate($schema));
	}//end testNoTableNoChange()

	/**
	 * Every missing column and the contact index are added with their options.
	 *
	 * @return void
	 */
	public function testMissingColumnsAndIndexAreAdded(): void {
		$added = [];
		$table = $this->createMock(ITable::class);
		$table->method('hasColumn')->willReturnCallback(static fn (string $name): bool => $name === 'state');
		$table->method('addColumn')->willReturnCallback(
			function (string $name, string $type, array $options) use (&$added) {
				$added[$name] = [$type, $options];
				return $this->createMock(IColumn::class);
			}
		);
		$table->method('hasIndex')->with('integriq_optout_contact')->willReturn(false);
		$table->expects($this->once())->method('addIndex')->with(['contact_ref'], 'integriq_optout_contact');
		$schema = $this->schemaWith($table);

		$this->assertSame($schema, $this->migrate($schema));

		$expected = Version2Date20261006100000::COLUMNS;
		unset($expected['state']);
		$this->assertSame($expected, $added);
	}//end testMissingColumnsAndIndexAreAdded()

	/**
	 * Only the index missing still returns the changed schema.
	 *
	 * @return void
	 */
	public function testOnlyTheIndexMissing(): void {
		$table = $this->createMock(ITable::class);
		$table->method('hasColumn')->willReturn(true);
		$table->expects($this->never())->method('addColumn');
		$table->method('hasIndex')->willReturn(false);
		$table->expects($this->once())->method('addIndex');
		$schema = $this->schemaWith($table);

		$this->assertSame($schema, $this->migrate($schema));
	}//end testOnlyTheIndexMissing()

	/**
	 * A table already complete returns null.
	 *
	 * @return void
	 */
	public function testCompleteTableNoChange(): void {
		$table = $this->createMock(ITable::class);
		$table->method('hasColumn')->willReturn(true);
		$table->method('hasIndex')->willReturn(true);
		$table->expects($this->never())->method('addColumn');
		$table->expects($this->never())->method('addIndex');

		$this->assertNull($this->migrate($this->schemaWith($table)));
	}//end testCompleteTableNoChange()
}//end class
