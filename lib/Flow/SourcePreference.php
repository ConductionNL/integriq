<?php

/**
 * A source's preference for another source once that one is connected.
 *
 * A configuration package can ship two ways to reach one provider, for example
 * a token source and an app source that mints its own tokens. Every flow step
 * names the package's own source; the package source says, in
 * `configuration.preferSource`, which source takes over and which configuration
 * path on that source proves it is connected. Until that path holds a value the
 * steps keep calling the package source, so the two routes stay alternatives.
 *
 * @category Flow
 * @package  OCA\Integriq\Flow
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @version GIT: <git_id>
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/github-app-wiring/specs/flow-nodes/spec.md#requirement-a-source-hands-its-calls-to-a-connected-preferred-source
 */

declare(strict_types=1);

namespace OCA\Integriq\Flow;

/**
 * Reads `configuration.preferSource` (`{source, whenSet}`) and the connected check.
 *
 * @spec openspec/changes/github-app-wiring/specs/flow-nodes/spec.md#requirement-a-source-hands-its-calls-to-a-connected-preferred-source
 */
final class SourcePreference {

	/**
	 * The configuration path checked when the rule names none.
	 */
	public const DEFAULT_WHEN_SET = 'authentication.credential';

	/**
	 * The reference of the source this source prefers, or null when it prefers none.
	 *
	 * @param array<string, mixed> $sourceData The source object's data.
	 *
	 * @return string|null
	 *
	 * @spec openspec/changes/github-app-wiring/specs/flow-nodes/spec.md#requirement-a-source-hands-its-calls-to-a-connected-preferred-source
	 */
	public static function preferred(array $sourceData): ?string {
		$reference = trim((string) (self::rule(sourceData: $sourceData)['source'] ?? ''));
		if ($reference === '') {
			return null;
		}

		return $reference;
	}//end preferred()

	/**
	 * Whether the preferred source holds a value at the rule's `whenSet` path.
	 *
	 * @param array<string, mixed> $sourceData    The preferring source's data.
	 * @param array<string, mixed> $preferredData The preferred source's data.
	 *
	 * @return bool
	 *
	 * @spec openspec/changes/github-app-wiring/specs/flow-nodes/spec.md#requirement-a-source-hands-its-calls-to-a-connected-preferred-source
	 */
	public static function connected(array $sourceData, array $preferredData): bool {
		$path  = trim((string) (self::rule(sourceData: $sourceData)['whenSet'] ?? self::DEFAULT_WHEN_SET));
		$value = (array) ($preferredData['configuration'] ?? []);
		foreach (explode('.', $path) as $segment) {
			$value = (((array) $value)[$segment] ?? null);
		}

		return in_array($value, [null, '', [], false], true) === false;
	}//end connected()

	/**
	 * The `preferSource` rule, empty when absent or not an object.
	 *
	 * @param array<string, mixed> $sourceData The source object's data.
	 *
	 * @return array<string, mixed>
	 */
	private static function rule(array $sourceData): array {
		$rule = (((array) ($sourceData['configuration'] ?? []))['preferSource'] ?? null);
		if (is_array($rule) === false) {
			return [];
		}

		return $rule;
	}//end rule()
}//end class
