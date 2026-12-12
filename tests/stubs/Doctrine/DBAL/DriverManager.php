<?php

/**
 * Doctrine DBAL DriverManager stub for PHPUnit tests.
 *
 * The app ships no doctrine/dbal of its own (a server provides it), so a bare
 * unit run sees only these stubs. They carry the methods the database seam
 * calls, so the seam can be driven over mocks; a real run maps the server's
 * DBAL instead (see tests/bootstrap.php).
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Stubs
 * @license  EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace Doctrine\DBAL;

use Closure;

/**
 * Minimal stub for Doctrine\DBAL\DriverManager.
 *
 * Test seam (stub only, the real class has none): a test sets `$factory` to
 * decide what getConnection() returns or throws; without one it returns a
 * stub connection that refuses to connect.
 */
final class DriverManager {

	/**
	 * Builds the connection for the given parameters, when a test sets it.
	 *
	 * @var (Closure(array<string,mixed>): Connection)|null
	 */
	public static ?Closure $factory = null;

	/**
	 * @param array<string,mixed> $params The connection parameters.
	 *
	 * @return Connection
	 */
	public static function getConnection(array $params): Connection {
		if (self::$factory !== null) {
			return (self::$factory)($params);
		}

		return new Connection($params);
	}
}
