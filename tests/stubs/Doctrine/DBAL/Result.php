<?php

/**
 * Doctrine DBAL Result stub for PHPUnit tests.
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

/**
 * Minimal stub for Doctrine\DBAL\Result; tests mock it. Like the DBAL 3 that
 * Nextcloud bundles, it has no getColumnName().
 */
class Result {

	/** @return array<string,mixed>|false */
	public function fetchAssociative() {
		return false;
	}

	public function columnCount(): int {
		return 0;
	}

	/** @return list<array<string,mixed>> */
	public function fetchAllAssociative(): array {
		return [];
	}

	public function free(): void {
	}
}
