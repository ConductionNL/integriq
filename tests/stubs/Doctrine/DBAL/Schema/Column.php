<?php

/**
 * Doctrine DBAL Column stub for PHPUnit tests.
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

use Doctrine\DBAL\Types\Type;

/**
 * Minimal stub for Doctrine\DBAL\Schema\Column.
 */
class Column {

	/**
	 * Constructor.
	 *
	 * @param string $name    The column name.
	 * @param Type   $type    The column type.
	 * @param bool   $notnull Whether the column refuses NULL.
	 */
	public function __construct(private readonly string $name, private readonly Type $type, private readonly bool $notnull = true) {
	}

	public function getName(): string {
		return $this->name;
	}

	public function getType(): Type {
		return $this->type;
	}

	public function getNotnull(): bool {
		return $this->notnull;
	}
}
