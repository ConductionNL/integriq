<?php

/**
 * Doctrine DBAL Type stub for PHPUnit tests.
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

namespace Doctrine\DBAL\Types;

/**
 * Minimal stub for Doctrine\DBAL\Types\Type.
 */
abstract class Type {

	/**
	 * The one registry, as DBAL keeps it.
	 *
	 * @var TypeRegistry|null
	 */
	private static ?TypeRegistry $registry = null;

	public static function getTypeRegistry(): TypeRegistry {
		if (self::$registry === null) {
			self::$registry = new TypeRegistry();
		}

		return self::$registry;
	}
}
