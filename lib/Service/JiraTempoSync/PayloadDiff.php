<?php

/**
 * Whether a synced payload changes the stored object.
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

/**
 * Compares only the fields the sync writes; other stored fields are not its business.
 *
 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
 */
final class PayloadDiff {
	public const CREATED   = 'created';
	public const UPDATED   = 'updated';
	public const UNCHANGED = 'unchanged';

	/**
	 * The change a payload makes.
	 *
	 * @param array<string, mixed>|null $stored The stored object, or null.
	 * @param array<string, mixed>      $fields The payload without `@self`.
	 *
	 * @return string `created`, `updated` or `unchanged`.
	 *
	 * @spec openspec/changes/jira-tempo-sync/specs/jira-tempo-sync/spec.md#requirement-the-sync-is-incremental-read-only-and-idempotent-req-jts-004
	 */
	public function change(array|null $stored, array $fields): string {
		if ($stored === null) {
			return self::CREATED;
		}

		foreach ($fields as $name => $value) {
			if ($this->same(left: ($stored[$name] ?? null), right: $value) === false) {
				return self::UPDATED;
			}
		}

		return self::UNCHANGED;
	}//end change()

	/**
	 * Whether two values are equal, with numbers compared by value.
	 *
	 * @param mixed $left  The stored value.
	 * @param mixed $right The payload's value.
	 *
	 * @return bool Equal.
	 */
	private function same(mixed $left, mixed $right): bool {
		if ($this->isNumber(value: $left) === true && $this->isNumber(value: $right) === true) {
			return abs((float)$left - (float)$right) < 0.000001;
		}

		if (is_array($left) === true && is_array($right) === true) {
			return $this->sameArray(left: $left, right: $right);
		}

		return $left === $right;
	}//end same()

	/**
	 * Whether a value is an int or a float.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool A number.
	 */
	private function isNumber(mixed $value): bool {
		return is_int($value) === true || is_float($value) === true;
	}//end isNumber()

	/**
	 * Whether two arrays hold the same keys and values.
	 *
	 * @param array<array-key, mixed> $left  The stored array.
	 * @param array<array-key, mixed> $right The payload's array.
	 *
	 * @return bool Equal.
	 */
	private function sameArray(array $left, array $right): bool {
		if (array_is_list($left) !== array_is_list($right) || count($left) !== count($right)) {
			return false;
		}

		foreach ($right as $key => $value) {
			if ($this->sameEntry(left: $left, entry: [$key, $value]) === false) {
				return false;
			}
		}

		return true;
	}//end sameArray()

	/**
	 * Whether the stored array holds one payload entry with an equal value.
	 *
	 * @param array<array-key, mixed>   $left  The stored array.
	 * @param array{0: array-key, 1: mixed} $entry The payload's key and value.
	 *
	 * @return bool Equal.
	 */
	private function sameEntry(array $left, array $entry): bool {
		return array_key_exists($entry[0], $left) === true && $this->same(left: $left[$entry[0]], right: $entry[1]) === true;
	}//end sameEntry()
}//end class
