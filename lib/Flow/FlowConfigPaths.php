<?php

/**
 * Integriq Flow Config Paths.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * The dot-path settings flow nodes read from their configuration: which value
 * to use when an optional path is absent, and which authored values are not a
 * usable path or path list.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

use OCP\IL10N;
use UnexpectedValueException;

/**
 * Reads and validates the dot-path values in a flow node's configuration.
 *
 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
 */
final class FlowConfigPaths {

	/**
	 * Use an optional dot-path config value, falling back to its default.
	 *
	 * @param mixed $value The authored value (null when the key is absent).
	 * @param string $default The default path.
	 *
	 * @return string The path to use.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public static function pathOrDefault(mixed $value, string $default): string {
		$path = trim((string)($value ?? ''));
		if ($path === '') {
			return $default;
		}

		return $path;
	}//end pathOrDefault()

	/**
	 * Reject optional config keys that are set but not a usable dot-path.
	 *
	 * Pass only the optional path keys of the step's configuration (for example
	 * `array_intersect_key($config, array_flip([...]))`); every key present
	 * must hold a non-empty string.
	 *
	 * @param array $paths The optional path keys present in the configuration.
	 * @param IL10N $l10n Translations for the rejection message.
	 *
	 * @return void
	 *
	 * @throws UnexpectedValueException When a value is set but unusable.
	 *
	 * @spec openspec/changes/archive/2026-12-07-flow-native-synchronization/design.md
	 */
	public static function assertOptionalPaths(array $paths, IL10N $l10n): void {
		foreach ($paths as $key => $value) {
			if (is_string($value) === false || trim($value) === '') {
				throw new UnexpectedValueException(
					$l10n->t('The "%1$s" field must be a non-empty dot-path when set.', [$key])
				);
			}
		}

	}//end assertOptionalPaths()

	/**
	 * Whether a config value is a non-empty list of non-empty strings, such as field paths.
	 *
	 * @param mixed $value The config value.
	 *
	 * @return bool
	 *
	 * @spec openspec/specs/flow-sync-steps/spec.md#requirement-a-content-scrub-step-redacts-or-blocks-secrets-and-personal-data-req-fss-004
	 */
	public static function isPathList(mixed $value): bool {
		if (is_array($value) === false || $value === [] || array_is_list($value) === false) {
			return false;
		}

		return array_filter($value, static fn (mixed $path): bool => self::isPath(path: $path) === false) === [];
	}//end isPathList()

	/**
	 * Whether a value is a non-empty string.
	 *
	 * @param mixed $path The value.
	 *
	 * @return bool
	 */
	private static function isPath(mixed $path): bool {
		return is_string($path) === true && trim($path) !== '';
	}//end isPath()
}//end class
