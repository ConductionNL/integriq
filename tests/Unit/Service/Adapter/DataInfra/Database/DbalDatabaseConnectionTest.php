<?php

/**
 * The DBAL connection binds by the seam's type names, caps rows and describes tables and views.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\Database
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-a-relational-database-is-a-source-with-declared-statements-req-dbsf-001
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Adapter\DataInfra\Database;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Result;
use Doctrine\DBAL\Schema\AbstractSchemaManager;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\View;
use Doctrine\DBAL\Types\Type;
use OCA\Integriq\Service\Adapter\DataInfra\Database\DatabaseSourceException;
use OCA\Integriq\Service\Adapter\DataInfra\Database\DbalDatabaseConnection;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A column type the registry knows, under the name `iq_whole_number`.
 */
final class WholeNumberType extends Type {

	/**
	 * The SQL declaration (unused by the seam).
	 *
	 * @param array<string,mixed> $column   The column.
	 * @param mixed               $platform The platform.
	 *
	 * @return string
	 */
	public function getSQLDeclaration(array $column, \Doctrine\DBAL\Platforms\AbstractPlatform $platform): string {
		return 'INTEGER';
	}

	/**
	 * The name, for DBAL 3.
	 *
	 * @return string
	 */
	public function getName(): string {
		return 'iq_whole_number';
	}
}//end class

/**
 * A column type the registry does not know: its name comes from the class.
 */
final class GeometryType extends Type {

	/**
	 * The SQL declaration (unused by the seam).
	 *
	 * @param array<string,mixed> $column   The column.
	 * @param mixed               $platform The platform.
	 *
	 * @return string
	 */
	public function getSQLDeclaration(array $column, \Doctrine\DBAL\Platforms\AbstractPlatform $platform): string {
		return 'GEOMETRY';
	}

	/**
	 * The name, for DBAL 3.
	 *
	 * @return string
	 */
	public function getName(): string {
		return 'iq_geometry';
	}
}//end class

/**
 * Covers DbalDatabaseConnection over a mocked DBAL connection.
 */
#[CoversClass(DbalDatabaseConnection::class)]
final class DbalDatabaseConnectionTest extends TestCase {

	/**
	 * The registered type instance.
	 *
	 * @var WholeNumberType|null
	 */
	private static ?WholeNumberType $wholeNumber = null;

	/**
	 * The mocked DBAL connection.
	 *
	 * @var Connection&MockObject
	 */
	private Connection $dbal;

	/**
	 * The connection under test.
	 *
	 * @var DbalDatabaseConnection
	 */
	private DbalDatabaseConnection $connection;

	/**
	 * Build the connection over a mock.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		$this->dbal = $this->createMock(Connection::class);
		$this->connection = new DbalDatabaseConnection(connection: $this->dbal);
	}//end setUp()

	/**
	 * A registered type instance, once per run (the registry refuses a second registration).
	 *
	 * @return WholeNumberType
	 */
	private static function wholeNumber(): WholeNumberType {
		if (self::$wholeNumber === null) {
			self::$wholeNumber = new WholeNumberType();
			$registry = Type::getTypeRegistry();
			if ($registry->has('iq_whole_number') === false) {
				$registry->register('iq_whole_number', self::$wholeNumber);
			}
		}

		return self::$wholeNumber;
	}//end wholeNumber()

	/**
	 * A result that yields the given rows, then false, and expects to be freed once.
	 *
	 * @param array<int,array<string,mixed>> $rows The rows.
	 *
	 * @return Result&MockObject
	 */
	private function resultOf(array $rows): Result {
		$result = $this->createMock(Result::class);
		$result->method('fetchAssociative')->willReturnOnConsecutiveCalls(...[...$rows, false]);
		$result->expects($this->once())->method('free');

		return $result;
	}//end resultOf()

	/**
	 * Values are bound with DBAL's types for the seam's names, and at most maxRows rows are read.
	 *
	 * @return void
	 */
	public function testAReadBindsByTypeNameAndStopsAtTheRowCap(): void {
		$this->dbal->expects($this->once())->method('executeQuery')
			->with(
				'SELECT * FROM zaken WHERE id > :after AND open = :open',
				['after' => '12', 'open' => true, 'gone' => null, 'naam' => 'x', 'datum' => '2026-12-01'],
				['after' => ParameterType::INTEGER, 'open' => ParameterType::BOOLEAN, 'gone' => ParameterType::NULL, 'naam' => ParameterType::STRING, 'datum' => ParameterType::STRING]
			)
			->willReturn($this->resultOf(rows: [['id' => 13], ['id' => 14], ['id' => 15]]));

		$rows = $this->connection->fetchRows(
			sql: 'SELECT * FROM zaken WHERE id > :after AND open = :open',
			parameters: ['after' => '12', 'open' => true, 'gone' => null, 'naam' => 'x', 'datum' => '2026-12-01'],
			types: ['after' => 'integer', 'open' => 'boolean', 'gone' => 'null', 'naam' => 'string', 'datum' => 'date'],
			maxRows: 2
		);

		self::assertSame([['id' => 13], ['id' => 14]], $rows);
	}//end testAReadBindsByTypeNameAndStopsAtTheRowCap()

	/**
	 * A result shorter than the cap is read to its end.
	 *
	 * @return void
	 */
	public function testAShortResultIsReadToItsEnd(): void {
		$this->dbal->method('executeQuery')->willReturn($this->resultOf(rows: [['id' => 1], ['id' => 2]]));

		self::assertSame([['id' => 1], ['id' => 2]], $this->connection->fetchRows(sql: 'SELECT id FROM zaken', parameters: [], types: [], maxRows: 10));
	}//end testAShortResultIsReadToItsEnd()

	/**
	 * A refused read is reported as a database source failure.
	 *
	 * @return void
	 */
	public function testARefusedReadIsReported(): void {
		$this->dbal->method('executeQuery')->willThrowException(new RuntimeException('relation "zaken" does not exist'));

		$this->expectException(DatabaseSourceException::class);
		$this->expectExceptionMessage('The database refused the statement: relation "zaken" does not exist');
		$this->connection->fetchRows(sql: 'SELECT id FROM zaken', parameters: [], types: [], maxRows: 10);
	}//end testARefusedReadIsReported()

	/**
	 * A write returns the affected-row count as an int, binding with DBAL's types.
	 *
	 * @return void
	 */
	public function testAWriteReturnsTheAffectedRows(): void {
		$this->dbal->expects($this->once())->method('executeStatement')
			->with('UPDATE zaken SET status = :status WHERE id = :id', ['status' => 'gesloten', 'id' => 12], ['status' => ParameterType::STRING, 'id' => ParameterType::INTEGER])
			->willReturn('3');

		self::assertSame(3, $this->connection->execute(sql: 'UPDATE zaken SET status = :status WHERE id = :id', parameters: ['status' => 'gesloten', 'id' => 12], types: ['status' => 'string', 'id' => 'integer']));
	}//end testAWriteReturnsTheAffectedRows()

	/**
	 * A refused write is reported as a database source failure.
	 *
	 * @return void
	 */
	public function testARefusedWriteIsReported(): void {
		$this->dbal->method('executeStatement')->willThrowException(new RuntimeException('permission denied for table zaken'));

		$this->expectException(DatabaseSourceException::class);
		$this->expectExceptionMessage('The database refused the statement: permission denied for table zaken');
		$this->connection->execute(sql: 'DELETE FROM zaken', parameters: [], types: []);
	}//end testARefusedWriteIsReported()

	/**
	 * Tables and views are described in name order up to the cap; catalogue views are left
	 * out; a view without listed columns is read from information_schema.columns, or failing that an empty select; unknown types are
	 * named after their class.
	 *
	 * @return void
	 */
	public function testTablesAndViewsAreDescribed(): void {
		$manager = $this->createMock(AbstractSchemaManager::class);
		$manager->method('listTableNames')->willReturn(['zaken', 'besluiten']);
		$manager->method('listViews')->willReturn([new View('information_schema.columns', 'SELECT 1'), new View('public.v_open', 'SELECT 1'), new View('v_kapot', 'SELECT 1')]);
		$listed = [];
		$manager->method('listTableColumns')->willReturnCallback(
			static function (string $table) use (&$listed): array {
				$listed[] = $table;

				return match ($table) {
					'besluiten' => [new Column('id', self::wholeNumber(), ['notnull' => true]), new Column('vlak', new GeometryType(), ['notnull' => false])],
					default => [],
				};
			}
		);
		$this->dbal->method('createSchemaManager')->willReturn($manager);
		$this->dbal->method('quoteIdentifier')->willReturnCallback(static fn (string $part): string => '"' . $part . '"');

		$catalogue = 'SELECT table_schema, column_name, data_type, is_nullable FROM information_schema.columns WHERE table_name = :view';
		$viewResult = $this->createMock(Result::class);
		$viewResult->method('fetchAllAssociative')->willReturn(
			[
				['TABLE_SCHEMA' => 'public', 'COLUMN_NAME' => 'zaaknummer', 'DATA_TYPE' => 'character varying', 'IS_NULLABLE' => 'NO'],
				['table_schema' => 'public', 'column_name' => 'status', 'data_type' => 'text', 'is_nullable' => 'YES'],
			]
		);
		$viewResult->expects($this->once())->method('free');
		$queries = [];
		$this->dbal->method('executeQuery')->willReturnCallback(
			static function (string $sql, array $parameters = []) use ($viewResult, $catalogue, &$queries): Result {
				$queries[] = [$sql, $parameters];
				if ($sql === $catalogue . ' AND table_schema = :schema ORDER BY table_schema, ordinal_position'
					&& $parameters === ['view' => 'v_open', 'schema' => 'public']
				) {
					return $viewResult;
				}

				throw new RuntimeException('view v_kapot is broken');
			}
		);

		$described = $this->connection->describe(maxTables: 3);

		self::assertSame(
			[
				[
					'name' => 'besluiten',
					'kind' => 'table',
					'columns' => [
						['name' => 'id', 'type' => 'iq_whole_number', 'nullable' => false],
						['name' => 'vlak', 'type' => 'geometry', 'nullable' => true],
					],
				],
				[
					'name' => 'public.v_open',
					'kind' => 'view',
					'columns' => [
						['name' => 'zaaknummer', 'type' => 'character varying', 'nullable' => false],
						['name' => 'status', 'type' => 'text', 'nullable' => true],
					],
				],
				['name' => 'v_kapot', 'kind' => 'view', 'columns' => []],
			],
			$described
		);
		self::assertSame(['besluiten', 'public.v_open', 'v_kapot'], $listed, 'past the cap, and catalogue views, are not described');
		self::assertSame(
			[
				[$catalogue . ' ORDER BY table_schema, ordinal_position', ['view' => 'v_kapot']],
				['SELECT * FROM "v_kapot" WHERE 1 = 0', []],
			],
			array_slice($queries, 1),
			'a view the catalogue cannot describe is tried once more with an empty select'
		);
	}//end testTablesAndViewsAreDescribed()

	/**
	 * An unqualified view takes its columns from the first schema outside the
	 * catalogue's own that holds it; without catalogue rows and without a driver
	 * that names result columns (DBAL 3), it has none, and nothing throws.
	 *
	 * @return void
	 */
	public function testAnUnqualifiedViewTakesTheFirstOwnSchema(): void {
		$manager = $this->createMock(AbstractSchemaManager::class);
		$manager->method('listTableNames')->willReturn([]);
		$manager->method('listViews')->willReturn([new View('v_open', 'SELECT 1'), new View('v_leeg', 'SELECT 1')]);
		$manager->method('listTableColumns')->willReturn([]);
		$this->dbal->method('createSchemaManager')->willReturn($manager);
		$this->dbal->method('quoteIdentifier')->willReturnCallback(static fn (string $part): string => '"' . $part . '"');

		$this->dbal->method('executeQuery')->willReturnCallback(
			function (string $sql, array $parameters = []): Result {
				$result = $this->createMock(Result::class);
				$result->method('columnCount')->willReturn(1);
				$rows = [];
				if (($parameters['view'] ?? null) === 'v_open') {
					$rows = [
						['table_schema' => 'information_schema', 'column_name' => 'x', 'data_type' => 'text', 'is_nullable' => 'YES'],
						['table_schema' => 'archief', 'column_name' => 'id', 'data_type' => 'integer', 'is_nullable' => 'NO'],
						['table_schema' => 'public', 'column_name' => 'id', 'data_type' => 'bigint', 'is_nullable' => 'NO'],
					];
				}

				$result->method('fetchAllAssociative')->willReturn($rows);

				return $result;
			}
		);

		self::assertSame(
			[
				['name' => 'v_leeg', 'kind' => 'view', 'columns' => []],
				['name' => 'v_open', 'kind' => 'view', 'columns' => [['name' => 'id', 'type' => 'integer', 'nullable' => false]]],
			],
			$this->connection->describe(maxTables: 5)
		);
	}//end testAnUnqualifiedViewTakesTheFirstOwnSchema()

	/**
	 * A table without listed columns is not read from an empty select: only a view is.
	 *
	 * @return void
	 */
	public function testAnEmptyTableIsNotProbed(): void {
		$manager = $this->createMock(AbstractSchemaManager::class);
		$manager->method('listTableNames')->willReturn(['leeg']);
		$manager->method('listViews')->willReturn([]);
		$manager->method('listTableColumns')->willReturn([]);
		$this->dbal->method('createSchemaManager')->willReturn($manager);
		$this->dbal->expects($this->never())->method('executeQuery');

		self::assertSame([['name' => 'leeg', 'kind' => 'table', 'columns' => []]], $this->connection->describe(maxTables: 10));
	}//end testAnEmptyTableIsNotProbed()

	/**
	 * A schema that cannot be read is reported.
	 *
	 * @return void
	 */
	public function testAnUnreadableSchemaIsReported(): void {
		$this->dbal->method('createSchemaManager')->willThrowException(new RuntimeException('no access to the catalogue'));

		$this->expectException(DatabaseSourceException::class);
		$this->expectExceptionMessage('The database schema could not be read: no access to the catalogue');
		$this->connection->describe(maxTables: 10);
	}//end testAnUnreadableSchemaIsReported()

	/**
	 * Closing closes the DBAL connection.
	 *
	 * @return void
	 */
	public function testCloseClosesTheConnection(): void {
		$this->dbal->expects($this->once())->method('close');

		$this->connection->close();
	}//end testCloseClosesTheConnection()
}//end class
