<?php

/**
 * The connector entries integriq publishes in its app manifest.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Adapter
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Adapter;

/**
 * Reads the `connectors[]` block of `src/manifest.json`.
 *
 * Per ADR-031 the manifest entry is the contract: an adapter reads its
 * capabilities and auth modes from here, never from a PHP constant.
 *
 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-each-registered-adapter-shall-declare-its-connector-manifest-entry-per-adr-024-with-a-fixed-minimum-field-set-req-dic-002
 */
class ConnectorManifest {

	/**
	 * Decoded entries by id, per manifest path, for the request.
	 *
	 * @var array<string,array<string,array<string,mixed>>>
	 */
	private static array $cache = [];

	/**
	 * Constructor.
	 *
	 * @param string|null $manifestPath The manifest to read; the app's own `src/manifest.json` when null.
	 */
	public function __construct(
		private readonly ?string $manifestPath = null,
	) {
	}//end __construct()

	/**
	 * The entry with this id, or null when the manifest declares none.
	 *
	 * @param string $id The connector id, e.g. `data-infra-s3`.
	 *
	 * @return array<string,mixed>|null
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-each-registered-adapter-shall-declare-its-connector-manifest-entry-per-adr-024-with-a-fixed-minimum-field-set-req-dic-002
	 */
	public function entry(string $id): ?array {
		return ($this->entries()[$id] ?? null);
	}//end entry()

	/**
	 * The capabilities the entry declares.
	 *
	 * @param string $id The connector id.
	 *
	 * @return array<int,string>
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-each-registered-adapter-shall-declare-its-connector-manifest-entry-per-adr-024-with-a-fixed-minimum-field-set-req-dic-002
	 */
	public function capabilities(string $id): array {
		return $this->stringList(id: $id, field: 'capabilities');
	}//end capabilities()

	/**
	 * The auth modes the entry declares.
	 *
	 * @param string $id The connector id.
	 *
	 * @return array<int,string>
	 *
	 * @spec openspec/specs/data-infra-connectors/spec.md#requirement-each-registered-adapter-shall-declare-its-connector-manifest-entry-per-adr-024-with-a-fixed-minimum-field-set-req-dic-002
	 */
	public function authModes(string $id): array {
		return $this->stringList(id: $id, field: 'authModes');
	}//end authModes()

	/**
	 * A list of strings from one field of an entry; empty when absent.
	 *
	 * @param string $id    The connector id.
	 * @param string $field The field name.
	 *
	 * @return array<int,string>
	 */
	private function stringList(string $id, string $field): array {
		$values = ($this->entry(id: $id)[$field] ?? []);
		if (is_array($values) === false) {
			return [];
		}

		return array_values(array_filter($values, 'is_string'));
	}//end stringList()

	/**
	 * All entries by id, read once per manifest path.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private function entries(): array {
		$path = ($this->manifestPath ?? dirname(__DIR__, 3) . '/src/manifest.json');
		if (isset(self::$cache[$path]) === true) {
			return self::$cache[$path];
		}

		$entries = [];
		foreach ($this->declaredConnectors(path: $path) as $entry) {
			if (is_array($entry) === true && is_string($entry['id'] ?? null) === true) {
				$entries[$entry['id']] = $entry;
			}
		}

		self::$cache[$path] = $entries;
		return $entries;
	}//end entries()

	/**
	 * The raw `connectors` array of the manifest at this path; empty when unreadable.
	 *
	 * @param string $path The manifest path.
	 *
	 * @return array<int|string,mixed>
	 */
	private function declaredConnectors(string $path): array {
		if (is_readable($path) === false) {
			return [];
		}

		$raw = file_get_contents($path);
		if ($raw === false) {
			return [];
		}

		$decoded = json_decode($raw, associative: true);
		if (is_array($decoded) === false || is_array($decoded['connectors'] ?? null) === false) {
			return [];
		}

		return $decoded['connectors'];
	}//end declaredConnectors()
}//end class
