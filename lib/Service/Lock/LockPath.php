<?php

/**
 * A lock path that fits Nextcloud's lock table.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Lock
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://www.integriq.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Lock;

/**
 * Builds the key handed to ILockingProvider.
 *
 * Without a memcache Nextcloud keeps locks in `oc_file_locks`, whose `key`
 * column is 64 characters. PostgreSQL and MySQL in strict mode refuse a
 * longer key, so the lock (and the work behind it) fails; SQLite and Redis do
 * not, which is how a 65-character key went unnoticed. A key that would not
 * fit keeps its prefix and replaces the id by its sha1, so it stays unique.
 */
final class LockPath {
	/**
	 * The length of `oc_file_locks.key`.
	 */
	public const MAX_LENGTH = 64;

	/**
	 * The lock path for one id under a prefix, never longer than MAX_LENGTH.
	 *
	 * @param string $prefix The prefix, such as `integriq/sync-run/`.
	 * @param string $id     The id the lock is for.
	 *
	 * @return string The path.
	 *
	 * @spec openspec/specs/synchronization-engine/spec.md#requirement-one-full-run-of-a-synchronization-at-a-time-and-a-failed-run-is-recorded-req-027
	 */
	public static function of(string $prefix, string $id): string {
		$path = $prefix . $id;
		if (strlen($path) <= self::MAX_LENGTH) {
			return $path;
		}

		return substr($prefix . sha1($id), 0, self::MAX_LENGTH);
	}//end of()
}//end class
