<?php

/**
 * Integration test: the database adapter against real PostgreSQL and MariaDB servers.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The unit tests drive DatabaseAdapter over a fake connection. This one drives
 * it over the real DBAL factory and a real server, so binding, keyset paging,
 * the statement timeout, schema discovery and error redaction are exercised by
 * the database itself. It self-SKIPS (never fails) unless a server is named:
 *
 *   INTEGRIQ_TEST_PGSQL   host:port:dbname:user:password of a PostgreSQL database
 *   INTEGRIQ_TEST_MYSQL   host:port:dbname:user:password of a MariaDB or MySQL database
 *   INTEGRIQ_NC_ROOT      a Nextcloud server checkout; tests/bootstrap.php maps its
 *                         doctrine/dbal (the app ships none of its own, and the
 *                         unit-test stubs are too thin for a real connection)
 *
 * Each database needs a table `zaken (id integer primary key, onderwerp text,
 * gestart date, status text)` holding exactly 1,200 rows with ids 1 to 1200.
 * The write test sets one row's status and puts it back.
 *
 * Run it for real:
 *   INTEGRIQ_NC_ROOT=/path/to/nextcloud \
 *   INTEGRIQ_TEST_PGSQL=127.0.0.1:5432:iqtest:iqtest:secret \
 *   INTEGRIQ_TEST_MYSQL=127.0.0.1:3306:iqtest:iqtest:secret \
 *   vendor/bin/phpunit -c phpunit-unit.xml --testsuite "Integration Tests" \
 *       --filter DatabaseAdapterLiveTest
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Integration\Database
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/sources-database-adapter/specs/data-infra-connectors/spec.md#requirement-a-relational-database-is-a-source-with-declared-statements-req-dbsf-001
 */

namespace OCA\Integriq\Tests\Integration\Database;

use OCA\Integriq\Service\Adapter\DataInfra\Database\DatabaseSourceException;
use OCA\Integriq\Service\Adapter\DataInfra\Database\DbalDatabaseConnectionFactory;
use OCA\Integriq\Service\Adapter\DataInfra\DatabaseAdapter;
use OCA\Integriq\Service\BrokeredCallService;
use OCA\OpenRegister\Service\Credential\CredentialBrokerService;
use OCP\IAppConfig;
use OCP\IL10N;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * The adapter's read, write, discovery and failure paths on a live server.
 */
class DatabaseAdapterLiveTest extends TestCase {

	/**
	 * Rows the seeded `zaken` table holds.
	 *
	 * @var integer
	 */
	private const ROWS = 1200;

	/**
	 * The servers this run may use, one per driver.
	 *
	 * @return array<string, array{0: string, 1: string}>
	 */
	public static function servers(): array {
		return [
			'PostgreSQL' => ['pdo_pgsql', 'INTEGRIQ_TEST_PGSQL'],
			'MariaDB' => ['pdo_mysql', 'INTEGRIQ_TEST_MYSQL'],
		];
	}//end servers()

	/**
	 * The adapter, built over the real DBAL factory, with the broker resolving to the server's password.
	 *
	 * @param string $password The password the broker hands back.
	 *
	 * @return DatabaseAdapter
	 */
	private function adapter(string $password): DatabaseAdapter {
		$l10n = $this->createMock(originalClassName: IL10N::class);
		$l10n->method('t')->willReturnArgument(0);

		$credentials = $this->createMock(originalClassName: BrokeredCallService::class);
		$credentials->method('hydrateInjectableCredentials')->willReturnCallback(
			static function (array $source) use ($password): array {
				$source['configuration']['authentication']['password'] = $password;

				return $source;
			}
		);

		return new DatabaseAdapter(
			credentialBroker: $this->createMock(originalClassName: CredentialBrokerService::class),
			appConfig: $this->createMock(originalClassName: IAppConfig::class),
			logger: $this->createMock(originalClassName: LoggerInterface::class),
			l10n: $l10n,
			connections: new DbalDatabaseConnectionFactory(),
			credentials: $credentials
		);
	}//end adapter()

	/**
	 * The connection named by an environment variable, or a skip.
	 *
	 * @param string $driver The DBAL driver.
	 * @param string $env    The variable naming the server.
	 *
	 * @return array{host: string, port: string, dbname: string, user: string, password: string}
	 */
	private function server(string $driver, string $env): array {
		$value = getenv($env);
		if (is_string($value) === false || $value === '') {
			$this->markTestSkipped(message: $env . ' is not set; no ' . $driver . ' server to run against.');
		}

		// The bootstrap maps the server's doctrine/dbal when INTEGRIQ_NC_ROOT is set.
		if (class_exists(\Doctrine\DBAL\DriverManager::class) === false) {
			$this->markTestSkipped(message: 'doctrine/dbal is not loadable: set INTEGRIQ_NC_ROOT to a Nextcloud server checkout.');
		}

		if (extension_loaded($driver) === false) {
			$this->markTestSkipped(message: 'The PHP extension ' . $driver . ' is not loaded.');
		}

		$parts = explode(separator: ':', string: $value, limit: 5);
		$this->assertCount(expectedCount: 5, haystack: $parts, message: $env . ' must be host:port:dbname:user:password');

		return ['host' => $parts[0], 'port' => $parts[1], 'dbname' => $parts[2], 'user' => $parts[3], 'password' => $parts[4]];
	}//end server()

	/**
	 * A database source over the given server, declaring a keyset read, a filtered read, a write and a slow read.
	 *
	 * @param string               $driver The DBAL driver.
	 * @param array<string,string> $server The connection.
	 *
	 * @return array<string,mixed>
	 */
	private static function source(string $driver, array $server): array {
		$sleep = 'SELECT 1 AS slept FROM pg_sleep(5)';
		if ($driver === 'pdo_mysql') {
			$sleep = 'SELECT SLEEP(5) AS slept';
		}

		return [
			'type' => 'database',
			'database' => [
				'driver' => $driver,
				'host' => $server['host'],
				'port' => $server['port'],
				'dbname' => $server['dbname'],
				'user' => $server['user'],
				'timeout' => 2,
			],
			'configuration' => ['authentication' => ['password' => ['credentialRef' => ['credentialName' => 'iqtest']]]],
			'statements' => [
				[
					'name' => 'zaken-sinds',
					'kind' => 'read',
					'sql' => 'SELECT id, onderwerp FROM zaken WHERE id > :after ORDER BY id LIMIT :limit',
					'pageKey' => 'id',
				],
				[
					'name' => 'zaak-op-onderwerp',
					'kind' => 'read',
					'sql' => 'SELECT id FROM zaken WHERE onderwerp = :onderwerp ORDER BY id',
					'parameters' => ['onderwerp'],
				],
				[
					'name' => 'zaak-status',
					'kind' => 'write',
					'sql' => 'UPDATE zaken SET status = :status WHERE id = :id',
					'parameters' => [['name' => 'id', 'type' => 'integer'], 'status'],
				],
				['name' => 'traag', 'kind' => 'read', 'sql' => $sleep],
			],
		];
	}//end source()

	/**
	 * 1,200 rows come back as keyset pages of 500, 500 and 200, in id order, each id once.
	 *
	 * @param string $driver The DBAL driver.
	 * @param string $env    The variable naming the server.
	 *
	 * @return void
	 */
	#[DataProvider('servers')]
	public function testAKeysetReadPagesThroughEveryRowOnce(string $driver, string $env): void {
		$server  = $this->server(driver: $driver, env: $env);
		$adapter = $this->adapter(password: $server['password']);
		$source  = self::source(driver: $driver, server: $server);

		$pages = [];
		$ids   = [];
		$after = 0;
		do {
			$page    = $adapter->read(source: $source, statement: 'zaken-sinds', parameters: [], after: $after, limit: 500);
			$pages[] = count($page['rows']);
			foreach ($page['rows'] as $row) {
				$ids[] = (int) $row['id'];
			}

			$after = $page['next'];
		} while ($after !== null && count($pages) < 10);

		$this->assertSame(expected: [500, 500, 200], actual: $pages);
		$this->assertSame(expected: range(1, self::ROWS), actual: $ids);
	}//end testAKeysetReadPagesThroughEveryRowOnce()

	/**
	 * A parameter is bound, never concatenated: an injection attempt is just a value that matches nothing.
	 *
	 * @param string $driver The DBAL driver.
	 * @param string $env    The variable naming the server.
	 *
	 * @return void
	 */
	#[DataProvider('servers')]
	public function testAParameterIsBoundNotConcatenated(string $driver, string $env): void {
		$server  = $this->server(driver: $driver, env: $env);
		$adapter = $this->adapter(password: $server['password']);
		$source  = self::source(driver: $driver, server: $server);

		$hit = $adapter->read(source: $source, statement: 'zaak-op-onderwerp', parameters: ['onderwerp' => 'zaak 7']);
		$this->assertSame(expected: [7], actual: array_map(static fn (array $row): int => (int) $row['id'], $hit['rows']));

		$attempt = $adapter->read(source: $source, statement: 'zaak-op-onderwerp', parameters: ['onderwerp' => "zaak 7' OR '1'='1"]);
		$this->assertSame(expected: [], actual: $attempt['rows']);
	}//end testAParameterIsBoundNotConcatenated()

	/**
	 * A declared write changes exactly the row it names.
	 *
	 * @param string $driver The DBAL driver.
	 * @param string $env    The variable naming the server.
	 *
	 * @return void
	 */
	#[DataProvider('servers')]
	public function testADeclaredWriteChangesOneRow(string $driver, string $env): void {
		$server  = $this->server(driver: $driver, env: $env);
		$adapter = $this->adapter(password: $server['password']);
		$source  = self::source(driver: $driver, server: $server);

		try {
			$result = $adapter->write(source: $source, statement: 'zaak-status', parameters: ['id' => 42, 'status' => 'gesloten']);
			$this->assertSame(expected: 1, actual: $result['affected']);
		} finally {
			$adapter->write(source: $source, statement: 'zaak-status', parameters: ['id' => 42, 'status' => 'open']);
		}
	}//end testADeclaredWriteChangesOneRow()

	/**
	 * Discovery lists the zaken table with its columns and leaves the system catalogue out.
	 *
	 * @param string $driver The DBAL driver.
	 * @param string $env    The variable naming the server.
	 *
	 * @return void
	 */
	#[DataProvider('servers')]
	public function testDiscoveryListsTheTableAndItsColumns(string $driver, string $env): void {
		$server  = $this->server(driver: $driver, env: $env);
		$adapter = $this->adapter(password: $server['password']);

		$tables = $adapter->discover(source: self::source(driver: $driver, server: $server))['tables'];
		$names  = array_map(static fn (array $table): string => strtolower((string) $table['name']), $tables);

		$this->assertContains(needle: 'zaken', haystack: $names);
		foreach ($names as $name) {
			$this->assertStringStartsNotWith(prefix: 'pg_', string: $name);
			$this->assertNotSame(expected: 'information_schema', actual: $name);
		}

		$zaken   = $tables[array_search('zaken', $names, true)];
		$columns = array_map(static fn (array $column): string => strtolower((string) $column['name']), $zaken['columns']);
		$this->assertSame(expected: ['id', 'onderwerp', 'gestart', 'status'], actual: $columns);
	}//end testDiscoveryListsTheTableAndItsColumns()

	/**
	 * The source's timeout cancels a statement that runs longer, instead of holding the request.
	 *
	 * @param string $driver The DBAL driver.
	 * @param string $env    The variable naming the server.
	 *
	 * @return void
	 */
	#[DataProvider('servers')]
	public function testTheTimeoutCancelsASlowStatement(string $driver, string $env): void {
		$server  = $this->server(driver: $driver, env: $env);
		$adapter = $this->adapter(password: $server['password']);

		$started = microtime(true);
		try {
			$result = $adapter->read(source: self::source(driver: $driver, server: $server), statement: 'traag');
			// MariaDB's max_statement_time ends SLEEP() early with 1 instead of raising.
			$this->assertSame(expected: 1, actual: (int) $result['rows'][0]['slept'], message: 'the sleep was interrupted');
		} catch (DatabaseSourceException $e) {
			$this->assertNotSame(expected: '', actual: $e->getMessage());
		}

		$this->assertLessThan(expected: 4.5, actual: (microtime(true) - $started), message: 'a 2 s timeout ends a 5 s statement');
	}//end testTheTimeoutCancelsASlowStatement()

	/**
	 * A refused login names the failure without carrying the password.
	 *
	 * @param string $driver The DBAL driver.
	 * @param string $env    The variable naming the server.
	 *
	 * @return void
	 */
	#[DataProvider('servers')]
	public function testARefusedLoginNeverCarriesThePassword(string $driver, string $env): void {
		$server = $this->server(driver: $driver, env: $env);
		$wrong  = 'not-the-password-' . bin2hex(random_bytes(4));

		try {
			$this->adapter(password: $wrong)->read(source: self::source(driver: $driver, server: $server), statement: 'zaken-sinds', after: 0, limit: 1);
			$this->fail(message: 'a wrong password must not connect');
		} catch (DatabaseSourceException $e) {
			$this->assertStringNotContainsString(needle: $wrong, haystack: $e->getMessage());
			$previous = $e->getPrevious();
			if ($previous !== null) {
				$this->assertStringNotContainsString(needle: $wrong, haystack: $previous->getMessage());
			}
		}
	}//end testARefusedLoginNeverCarriesThePassword()
}//end class
