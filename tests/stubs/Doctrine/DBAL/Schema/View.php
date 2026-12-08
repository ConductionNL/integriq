<?php

/**
 * Doctrine DBAL View stub for PHPUnit tests.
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
 * Minimal stub for Doctrine\DBAL\Schema\View.
 */
class View {

	/**
	 * Constructor.
	 *
	 * @param string $name The view name, possibly schema-qualified.
	 * @param string $sql  The view's SQL.
	 */
	public function __construct(private readonly string $name, private readonly string $sql = '') {
	}

	public function getName(): string {
		return $this->name;
	}

	public function getSql(): string {
		return $this->sql;
	}
}
