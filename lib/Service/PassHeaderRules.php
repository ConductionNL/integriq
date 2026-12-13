<?php

/**
 * Integriq PassHeaderRules.
 *
 * The rules for a connection declaration's `passHeaders`: a list of HTTP
 * header names (RFC 9110 tokens), none of which may override the source's
 * credential, session or target. ConnectionDeclarationValidator asks this
 * class; connections.schema.json states the same rules.
 *
 * @category Service
 * @package  OCA\Integriq\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @version GIT: <git_id>
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/passwork-source/specs/connection-registry/spec.md#requirement-a-declaration-may-withhold-bodies-and-pass-named-headers-req-conn-009
 */

declare(strict_types=1);

namespace OCA\Integriq\Service;

/**
 * Checks the header names a connection declaration lets an app pass.
 *
 * @spec openspec/changes/passwork-source/specs/connection-registry/spec.md#requirement-a-declaration-may-withhold-bodies-and-pass-named-headers-req-conn-009
 */
class PassHeaderRules {

	/**
	 * Headers a declaration may never pass, lower case: they would override the
	 * source's credential, session or target (passwork-source design D1).
	 *
	 * @var string[]
	 */
	public const FORBIDDEN = ['authorization', 'proxy-authorization', 'cookie', 'host'];

	/**
	 * Whether a value is a list of HTTP header names.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/passwork-source/specs/connection-registry/spec.md#requirement-a-declaration-may-withhold-bodies-and-pass-named-headers-req-conn-009
	 */
	public function isHeaderList(mixed $value): bool {
		if (is_array($value) === false || array_is_list($value) === false) {
			return false;
		}

		foreach ($value as $item) {
			if (is_string($item) === false || preg_match("/^[A-Za-z0-9!#$%&'*+.^_`|~-]+$/", $item) !== 1) {
				return false;
			}
		}

		return true;
	}//end isHeaderList()

	/**
	 * One error per header in a `passHeaders` list that may never be passed.
	 *
	 * @param mixed  $value The `passHeaders` value; anything but a header list yields none (its type check reports it).
	 * @param string $path  JSON pointer of the `passHeaders` field.
	 *
	 * @return string[] Messages naming the path, which names the connection, and the header as written.
	 *
	 * @spec openspec/changes/passwork-source/specs/connection-registry/spec.md#scenario-a-credential-header-cannot-be-passed
	 */
	public function errors(mixed $value, string $path): array {
		if ($this->isHeaderList(value: $value) === false) {
			return [];
		}

		$errors = [];
		foreach ($value as $header) {
			if (in_array(strtolower($header), self::FORBIDDEN, true) === true) {
				$errors[] = $path . ': may not pass "' . $header . '"';
			}
		}

		return $errors;
	}//end errors()

	/**
	 * The headers a caller sent that its connection lets through.
	 *
	 * A header passes when its name, compared case-insensitively, is listed in the
	 * declaration's `passHeaders` and is not a forbidden header. Every other header
	 * is dropped without failing the call; a value that is not a string is dropped too.
	 *
	 * @param array<mixed>               $headers     The caller's headers, name to value.
	 * @param array<string|int,mixed>    $declaration The connection's declaration.
	 *
	 * @return array<string,string> The headers to send, as the caller named them.
	 *
	 * @spec openspec/changes/passwork-source/specs/connection-registry/spec.md#scenario-only-the-listed-header-reaches-the-source
	 */
	public function passed(array $headers, array $declaration): array {
		$listed = $declaration['passHeaders'] ?? [];
		if ($this->isHeaderList(value: $listed) === false) {
			return [];
		}

		$allowed = array_diff(array_map('strtolower', $listed), self::FORBIDDEN);
		$passed  = [];
		foreach ($headers as $name => $value) {
			if (is_string($value) === true && in_array(strtolower((string)$name), $allowed, true) === true) {
				$passed[(string)$name] = $value;
			}
		}

		return $passed;
	}//end passed()
}//end class
