<?php

/**
 * Integriq App Config Migration Plan.
 *
 * What a configuration package's `app-config-migration.json` asks: which
 * app-config values go to which field of which configuration object of the
 * package. Pure: it reads values it is given and returns field writes, so the
 * repair step that performs them stays small and this logic is tested alone.
 *
 * @category Service
 * @package  OCA\Integriq\Service\ConfigurationHandlers
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://www.Integriq.nl
 *
 * @spec openspec/changes/integration-configuration-packages/specs/jira-tempo-sync/spec.md#requirement-old-settings-move-into-the-configuration-once-req-jts-035
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\ConfigurationHandlers;

/**
 * Turns a migration plan and the stored app-config values into field writes.
 *
 * A plan entry: `{from, path, type, slug, to}` plus optional `encode: json`
 * (the target field holds JSON text, as a settings mapping's values do),
 * `jsonPath` (a path inside that JSON text) and `template` (text in which
 * `{{ value }}` is replaced by the value, a list joined with ", "). An absent,
 * null, empty-string or empty-list value writes nothing.
 *
 * @spec openspec/changes/integration-configuration-packages/specs/jira-tempo-sync/spec.md#requirement-old-settings-move-into-the-configuration-once-req-jts-035
 */
final class AppConfigMigrationPlan {

	/**
	 * The placeholder a template replaces.
	 */
	public const PLACEHOLDER = '{{ value }}';

	/**
	 * The field writes the plan asks for.
	 *
	 * @param array<string, mixed>  $plan   The decoded `app-config-migration.json`.
	 * @param array<string, string> $stored App-config key => stored text.
	 *
	 * @return list<array{type: string, slug: string, to: string, value: mixed, encode: string, jsonPath: string}>
	 *
	 * @spec openspec/changes/integration-configuration-packages/specs/jira-tempo-sync/spec.md#requirement-old-settings-move-into-the-configuration-once-req-jts-035
	 */
	public function writes(array $plan, array $stored): array {
		$decoded = [];
		foreach ($stored as $key => $text) {
			$value = json_decode($text, true);
			if (is_array($value) === true) {
				$decoded[$key] = $value;
			}
		}

		$writes = [];
		foreach ((array)($plan['writes'] ?? []) as $entry) {
			if (is_array($entry) === false) {
				continue;
			}

			$value = self::valueAt(data: ($decoded[(string)($entry['from'] ?? '')] ?? []), path: (string)($entry['path'] ?? ''));
			if (self::isEmpty(value: $value) === true) {
				continue;
			}

			$writes[] = [
				'type'     => (string)($entry['type'] ?? ''),
				'slug'     => (string)($entry['slug'] ?? ''),
				'to'       => (string)($entry['to'] ?? ''),
				'value'    => self::templated(value: $value, template: ($entry['template'] ?? null)),
				'encode'   => (string)($entry['encode'] ?? ''),
				'jsonPath' => (string)($entry['jsonPath'] ?? ''),
			];
		}//end foreach

		return $writes;
	}//end writes()

	/**
	 * The plan's keys that hold a value, for the log; never their values.
	 *
	 * @param array<string, mixed>  $plan   The plan.
	 * @param array<string, string> $stored App-config key => stored text.
	 *
	 * @return list<string> The `key.path` of each listed value that is set.
	 *
	 * @spec openspec/changes/integration-configuration-packages/specs/jira-tempo-sync/spec.md#requirement-old-settings-move-into-the-configuration-once-req-jts-035
	 */
	public function setWarnings(array $plan, array $stored): array {
		$found = [];
		foreach ((array)($plan['warnWhenSet'] ?? []) as $entry) {
			[$key, $path] = array_pad(explode(':', (string)$entry, 2), 2, '');
			$data = json_decode((string)($stored[$key] ?? ''), true);
			if (is_array($data) === true && self::isEmpty(value: self::valueAt(data: $data, path: $path)) === false) {
				$found[] = $key . '.' . $path;
			}
		}

		return $found;
	}//end setWarnings()

	/**
	 * An entity with one write applied; the same entity when the field already holds the value.
	 *
	 * @param array<string, mixed>                                       $entity The stored entity.
	 * @param array{to: string, value: mixed, encode: string, jsonPath: string} $write  The write.
	 *
	 * @return array<string, mixed>
	 *
	 * @spec openspec/changes/integration-configuration-packages/specs/jira-tempo-sync/spec.md#requirement-old-settings-move-into-the-configuration-once-req-jts-035
	 */
	public function apply(array $entity, array $write): array {
		$value = $write['value'];
		if ($write['encode'] === 'json') {
			if ($write['jsonPath'] !== '') {
				$document = json_decode((string)self::valueAt(data: $entity, path: $write['to']), true);
				$value    = self::withValue(data: self::arrayOrEmpty(value: $document), path: $write['jsonPath'], value: $value);
			}

			$value = (string)json_encode($value, (JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
		}

		return self::withValue(data: $entity, path: $write['to'], value: $value);
	}//end apply()

	/**
	 * The value at a dot path, or null.
	 *
	 * @param array<string, mixed> $data The data.
	 * @param string               $path The dot path; empty for the data itself.
	 *
	 * @return mixed
	 */
	private static function valueAt(array $data, string $path): mixed {
		if ($path === '') {
			return $data;
		}

		$value = $data;
		foreach (explode('.', $path) as $segment) {
			if (is_array($value) === false || array_key_exists($segment, $value) === false) {
				return null;
			}

			$value = $value[$segment];
		}

		return $value;
	}//end valueAt()

	/**
	 * The data with the value set at a dot path, creating the levels it needs.
	 *
	 * @param array<string, mixed> $data  The data.
	 * @param string               $path  The dot path.
	 * @param mixed                $value The value.
	 *
	 * @return array<string, mixed>
	 */
	private static function withValue(array $data, string $path, mixed $value): array {
		$segments = explode('.', $path);
		$head     = array_shift($segments);
		if ($segments === []) {
			$data[$head] = $value;
			return $data;
		}

		$child       = ($data[$head] ?? []);
		$data[$head] = self::withValue(data: self::arrayOrEmpty(value: $child), path: implode('.', $segments), value: $value);

		return $data;
	}//end withValue()

	/**
	 * The value when it is an array, else an empty array.
	 *
	 * @param mixed $value The value.
	 *
	 * @return array<string, mixed>
	 */
	private static function arrayOrEmpty(mixed $value): array {
		if (is_array($value) === true) {
			return $value;
		}

		return [];
	}//end arrayOrEmpty()

	/**
	 * Whether a value writes nothing: absent, null, empty text or an empty list.
	 *
	 * @param mixed $value The value.
	 *
	 * @return bool
	 */
	private static function isEmpty(mixed $value): bool {
		return $value === null || $value === '' || $value === [];
	}//end isEmpty()

	/**
	 * The value placed in its template, a list joined with ", "; the value itself without one.
	 *
	 * @param mixed $value    The value.
	 * @param mixed $template The template, or null.
	 *
	 * @return mixed
	 */
	private static function templated(mixed $value, mixed $template): mixed {
		if (is_string($template) === false || $template === '') {
			return $value;
		}

		$text = $value;
		if (is_array($value) === true) {
			$text = implode(', ', array_map('strval', $value));
		}

		return str_replace(self::PLACEHOLDER, (string)$text, $template);
	}//end templated()
}//end class
