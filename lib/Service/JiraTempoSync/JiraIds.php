<?php

/**
 * Deterministic ids for objects synced from Jira and Tempo.
 *
 * @category Service
 * @package  OCA\Integriq\Service\JiraTempoSync
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\JiraTempoSync;

use InvalidArgumentException;

/**
 * UUIDv5 in the URL namespace over `jira:<kind>:<id>`.
 *
 * A port of jira-migration `importer/transform.py` `deterministic_uuid()`, so the
 * live sync and the historical load write the same `@self.id` and upsert one
 * object instead of two.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
 */
final class JiraIds {

	/**
	 * RFC 4122 namespace for URLs (Python `uuid.NAMESPACE_URL`).
	 */
	public const NAMESPACE_URL = '6ba7b811-9dad-11d1-80b4-00c04fd430c8';

	/**
	 * The exact string that is hashed.
	 *
	 * @param string     $kind  The object kind (issue, worklog, project, ...).
	 * @param string|int $ident The identifier within that kind.
	 *
	 * @return string `jira:<kind>:<id>`.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function key(string $kind, string|int $ident): string {
		return 'jira:' . $kind . ':' . $ident;
	}//end key()

	/**
	 * The id the Python importer gives this object.
	 *
	 * @param string     $kind  The object kind.
	 * @param string|int $ident The identifier within that kind.
	 *
	 * @return string A lower-case UUIDv5.
	 *
	 * @throws InvalidArgumentException When the identifier is empty.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-ids-are-identical-to-the-python-importers-req-jts-003
	 */
	public function uuid(string $kind, string|int $ident): string {
		if ($ident === '') {
			throw new InvalidArgumentException('JiraIds::uuid(' . $kind . '): identifier must not be empty');
		}

		$namespace = (string)hex2bin(str_replace('-', '', self::NAMESPACE_URL));
		$hash      = sha1($namespace . $this->key(kind: $kind, ident: $ident));

		return $this->formatted(hash: $hash);
	}//end uuid()

	/**
	 * A SHA-1 hash laid out as a version-5 UUID.
	 *
	 * @param string $hash The hex SHA-1 hash.
	 *
	 * @return string The lower-case UUIDv5.
	 */
	private function formatted(string $hash): string {
		$timeHi = ((hexdec(substr($hash, 12, 4)) & 0x0fff) | 0x5000);
		$clock  = ((hexdec(substr($hash, 16, 4)) & 0x3fff) | 0x8000);

		return sprintf('%s-%s-%04x-%04x-%s', substr($hash, 0, 8), substr($hash, 8, 4), $timeHi, $clock, substr($hash, 20, 12));
	}//end formatted()
}//end class
