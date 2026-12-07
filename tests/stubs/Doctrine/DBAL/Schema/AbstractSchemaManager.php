<?php

/**
 * Doctrine DBAL AbstractSchemaManager stub for PHPUnit tests.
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

namespace Doctrine\DBAL\Schema;

/**
 * Minimal stub for Doctrine\DBAL\Schema\AbstractSchemaManager; tests mock it.
 */
abstract class AbstractSchemaManager {

	/** @return array<int,string> */
	public function listTableNames(): array {
		return [];
	}

	/** @return array<int|string,View> */
	public function listViews(): array {
		return [];
	}

	/** @return array<string,Column> */
	public function listTableColumns(string $table, ?string $database = null): array {
		return [];
	}
}
