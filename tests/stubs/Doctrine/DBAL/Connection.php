<?php

/**
 * Doctrine DBAL Connection stub for PHPUnit tests.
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

use Doctrine\DBAL\Schema\AbstractSchemaManager;
use LogicException;

/**
 * Minimal stub for Doctrine\DBAL\Connection; tests mock it.
 */
class Connection {

	/**
	 * Constructor.
	 *
	 * @param array<string,mixed> $params The parameters DriverManager was given.
	 */
	public function __construct(private readonly array $params = []) {
	}

	/** @return array<string,mixed> */
	public function getParams(): array {
		return $this->params;
	}

	/** @return mixed */
	public function getNativeConnection() {
		throw new LogicException('The DBAL stub cannot connect.');
	}

	public function executeQuery(string $sql, array $params = [], array $types = []): Result {
		throw new LogicException('The DBAL stub cannot run a query.');
	}

	/** @return int|string */
	public function executeStatement(string $sql, array $params = [], array $types = []) {
		throw new LogicException('The DBAL stub cannot run a statement.');
	}

	public function createSchemaManager(): AbstractSchemaManager {
		throw new LogicException('The DBAL stub has no schema manager.');
	}

	public function quoteIdentifier(string $identifier): string {
		return '"' . str_replace('"', '""', $identifier) . '"';
	}

	public function close(): void {
	}
}
