<?php

/**
 * Doctrine DBAL TypeRegistry stub for PHPUnit tests.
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

use RuntimeException;

/**
 * Minimal stub for Doctrine\DBAL\Types\TypeRegistry: names type instances.
 */
final class TypeRegistry {

	/**
	 * Type instances by name.
	 *
	 * @var array<string,Type>
	 */
	private array $instances = [];

	public function has(string $name): bool {
		return isset($this->instances[$name]);
	}

	public function register(string $name, Type $type): void {
		$this->instances[$name] = $type;
	}

	public function lookupName(Type $type): string {
		$name = array_search($type, $this->instances, true);
		if ($name === false) {
			throw new RuntimeException(sprintf('Type of the class %s is not registered.', get_class($type)));
		}

		return (string) $name;
	}
}
