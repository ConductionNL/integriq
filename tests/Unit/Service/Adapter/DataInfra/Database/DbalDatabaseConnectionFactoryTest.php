<?php

/**
 * The DBAL factory connects eagerly with a timeout, sets the statement timeout per platform and hides the password.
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
use Doctrine\DBAL\DriverManager;
use OCA\Integriq\Service\Adapter\DataInfra\Database\DatabaseConnectionSettings;
use OCA\Integriq\Service\Adapter\DataInfra\Database\DatabaseSourceException;
use OCA\Integriq\Service\Adapter\DataInfra\Database\DbalDatabaseConnection;
use OCA\Integriq\Service\Adapter\DataInfra\Database\DbalDatabaseConnectionFactory;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Covers DbalDatabaseConnectionFactory over the DBAL stub's DriverManager seam.
 */
#[CoversClass(DbalDatabaseConnectionFactory::class)]
#[UsesClass(DbalDatabaseConnection::class)]
#[UsesClass(DatabaseConnectionSettings::class)]
final class DbalDatabaseConnectionFactoryTest extends TestCase {

	/**
	 * The parameters DriverManager was given, per call.
	 *
	 * @var array<int,array<string,mixed>>
	 */
	private array $params = [];

	/**
	 * Skip on a real DBAL: the factory seam exists on the test stub only.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		if (property_exists(DriverManager::class, 'factory') === false) {
			self::markTestSkipped('A real doctrine/dbal is loaded; the live database test covers the factory there.');
		}
	}//end setUp()

	/**
	 * Remove the seam again.
	 *
	 * @return void
	 */
	protected function tearDown(): void {
		if (property_exists(DriverManager::class, 'factory') === true) {
			DriverManager::$factory = null;
		}
	}//end tearDown()

	/**
	 * Have DriverManager hand out the given connection, recording its parameters.
	 *
	 * @param Connection $connection The connection to return.
	 *
	 * @return void
	 */
	private function driverManagerReturns(Connection $connection): void {
		DriverManager::$factory = function (array $params) use ($connection): Connection {
			$this->params[] = $params;

			return $connection;
		};
	}//end driverManagerReturns()

	/**
	 * Settings for a driver.
	 *
	 * @param string   $driver   The driver.
	 * @param int|null $port     The port.
	 * @param string   $charset  The charset.
	 * @param string   $password The password.
	 *
	 * @return DatabaseConnectionSettings
	 */
	private static function settings(string $driver, ?int $port = 5432, string $charset = 'utf8', string $password = 's3cret'): DatabaseConnectionSettings {
		return new DatabaseConnectionSettings(
			driver: $driver,
			host: 'db.example.nl',
			port: $port,
			dbname: 'zaken',
			user: 'integriq_read',
			password: $password,
			timeoutSeconds: 20,
			charset: $charset
		);
	}//end settings()

	/**
	 * A driver is available only when it is one the seam supports and its extension is loaded.
	 *
	 * @return void
	 */
	public function testADriverIsAvailableWhenItsExtensionIsLoaded(): void {
		$factory = new DbalDatabaseConnectionFactory();

		self::assertSame(extension_loaded('pdo_pgsql'), $factory->driverAvailable(driver: 'pdo_pgsql'));
		self::assertSame(extension_loaded('pdo_mysql'), $factory->driverAvailable(driver: 'pdo_mysql'));
		self::assertSame(extension_loaded('pdo_sqlsrv'), $factory->driverAvailable(driver: 'pdo_sqlsrv'));
		self::assertFalse($factory->driverAvailable(driver: 'pdo_sqlite'), 'SQLite is not a source driver, loaded or not');
		self::assertFalse($factory->driverAvailable(driver: 'mysql'));
	}//end testADriverIsAvailableWhenItsExtensionIsLoaded()

	/**
	 * PostgreSQL connects now, with the connect timeout, port and charset, then gets a statement timeout in milliseconds.
	 *
	 * @return void
	 */
	public function testPostgresConnectsNowAndGetsAStatementTimeout(): void {
		/** @var Connection&MockObject $dbal */
		$dbal = $this->createMock(Connection::class);
		$dbal->expects($this->once())->method('getNativeConnection');
		$dbal->expects($this->once())->method('executeStatement')->with('SET statement_timeout = 20000');
		$dbal->expects($this->once())->method('close');
		$this->driverManagerReturns(connection: $dbal);

		$connection = (new DbalDatabaseConnectionFactory())->open(settings: self::settings(driver: 'pdo_pgsql'));

		self::assertInstanceOf(DbalDatabaseConnection::class, $connection);
		self::assertSame(
			[[
				'driver' => 'pdo_pgsql',
				'host' => 'db.example.nl',
				'dbname' => 'zaken',
				'user' => 'integriq_read',
				'password' => 's3cret',
				'driverOptions' => [PDO::ATTR_TIMEOUT => 20],
				'port' => 5432,
				'charset' => 'utf8',
			]],
			$this->params
		);
		$connection->close();
	}//end testPostgresConnectsNowAndGetsAStatementTimeout()

	/**
	 * MySQL is told both timeouts; the one the server does not know is skipped, and no port or charset is sent when unset.
	 *
	 * @return void
	 */
	public function testMysqlTriesBothTimeoutsAndOmitsUnsetSettings(): void {
		$run = [];
		/** @var Connection&MockObject $dbal */
		$dbal = $this->createMock(Connection::class);
		$dbal->method('executeStatement')->willReturnCallback(
			static function (string $sql) use (&$run): int {
				$run[] = $sql;
				if (str_contains($sql, 'max_execution_time') === true) {
					throw new RuntimeException('Unknown system variable max_execution_time');
				}

				return 0;
			}
		);
		$this->driverManagerReturns(connection: $dbal);

		(new DbalDatabaseConnectionFactory())->open(settings: self::settings(driver: 'pdo_mysql', port: null, charset: ''));

		self::assertSame(['SET SESSION max_execution_time = 20000', 'SET SESSION max_statement_time = 20'], $run);
		self::assertArrayNotHasKey('port', $this->params[0]);
		self::assertArrayNotHasKey('charset', $this->params[0]);
	}//end testMysqlTriesBothTimeoutsAndOmitsUnsetSettings()

	/**
	 * SQL Server runs no timeout statement: its timeout is a driver option.
	 *
	 * @return void
	 */
	public function testSqlServerRunsNoTimeoutStatement(): void {
		/** @var Connection&MockObject $dbal */
		$dbal = $this->createMock(Connection::class);
		$dbal->expects($this->never())->method('executeStatement');
		$this->driverManagerReturns(connection: $dbal);

		(new DbalDatabaseConnectionFactory())->open(settings: self::settings(driver: 'pdo_sqlsrv'));

		self::assertSame(20, $this->params[0]['driverOptions'][PDO::ATTR_TIMEOUT]);
	}//end testSqlServerRunsNoTimeoutStatement()

	/**
	 * An unreachable database is reported with its host, and the password a driver echoes is masked.
	 *
	 * @return void
	 */
	public function testAFailedConnectIsReportedWithoutThePassword(): void {
		/** @var Connection&MockObject $dbal */
		$dbal = $this->createMock(Connection::class);
		$dbal->method('getNativeConnection')->willThrowException(new RuntimeException('authentication failed for password "s3cret"'));
		$dbal->expects($this->never())->method('executeStatement');
		$this->driverManagerReturns(connection: $dbal);

		$this->expectException(DatabaseSourceException::class);
		$this->expectExceptionMessage('The database at db.example.nl could not be reached: authentication failed for password "***"');
		(new DbalDatabaseConnectionFactory())->open(settings: self::settings(driver: 'pdo_pgsql'));
	}//end testAFailedConnectIsReportedWithoutThePassword()

	/**
	 * Without a password the driver's message is passed on as is.
	 *
	 * @return void
	 */
	public function testWithoutAPasswordTheMessageIsKept(): void {
		DriverManager::$factory = static function (array $params): Connection {
			throw new RuntimeException('could not find driver');
		};

		$this->expectException(DatabaseSourceException::class);
		$this->expectExceptionMessage('The database at db.example.nl could not be reached: could not find driver');
		(new DbalDatabaseConnectionFactory())->open(settings: self::settings(driver: 'pdo_pgsql', password: ''));
	}//end testWithoutAPasswordTheMessageIsKept()
}//end class
