<?php

/**
 * A binding over a HAL registry that answers one record per identifier.
 *
 * @category Provider
 * @package  OCA\Integriq\PropertySource\Provider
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

namespace OCA\Integriq\PropertySource\Provider;

use OCA\Integriq\PropertySource\Exception\SourceUnreachableException;
use OCA\Integriq\PropertySource\PropertySourceProviderInterface;
use OCA\Integriq\PropertySource\RegistrySourceGateway;

/**
 * Reads `<collection>/<identifier>` for a record and searches `<collection>` for suggestions.
 *
 * The Haal Centraal registries (BRK Bevragen, WOZ Bevragen) answer this way;
 * a subclass names the collection, the identifier field and its search.
 *
 * @spec openspec/changes/brk-woz-property-sources/specs/registry-field-source/spec.md#requirement-brk-and-woz-bind-to-their-hal-registries-req-rfs-009
 */
abstract class HalRecordPropertySource implements PropertySourceProviderInterface {
	/**
	 * Constructor.
	 *
	 * @param RegistrySourceGateway $gateway The one way to reach a source.
	 */
	public function __construct(private readonly RegistrySourceGateway $gateway) {
	}//end __construct()

	/**
	 * The slug of the seeded source this binding reads through.
	 *
	 * @return string The source slug.
	 */
	abstract protected function sourceSlug(): string;

	/**
	 * The registry's collection path, for example `/wozobjecten`.
	 *
	 * @return string The collection path.
	 */
	abstract protected function collection(): string;

	/**
	 * The field of a record that holds its identifier.
	 *
	 * @return string The identifier field.
	 */
	abstract protected function identifierField(): string;

	/**
	 * The search query a type-ahead query becomes, or null when the registry cannot search it.
	 *
	 * @param string $query The partial query.
	 *
	 * @return array<string,string>|null The query parameters.
	 */
	abstract protected function searchQuery(string $query): ?array;

	/**
	 * The label of a record in a suggestion.
	 *
	 * @param array<string,mixed> $record The record.
	 *
	 * @return string The label.
	 */
	abstract protected function labelOf(array $record): string;

	/**
	 * Type-ahead over the registry's search.
	 *
	 * @param string              $query  Partial query.
	 * @param array<string,mixed> $config Declared configuration; `source` overrides the slug.
	 *
	 * @return array<int,array<string,mixed>> Suggestions with `identifier` and `label`.
	 *
	 * @spec openspec/changes/brk-woz-property-sources/specs/registry-field-source/spec.md#requirement-brk-and-woz-bind-to-their-hal-registries-req-rfs-009
	 */
	public function suggest(string $query, array $config = []): array {
		$search = $this->searchQuery(query: trim($query));
		if ($search === null) {
			return [];
		}

		$body = $this->gateway->read($this->id(), $this->slugOf(config: $config), $this->collection(), $search);

		$out = [];
		foreach ($this->embeddedRecords(body: $body) as $record) {
			$identifier = (string)($record[$this->identifierField()] ?? '');
			if ($identifier !== '') {
				$out[] = ['identifier' => $identifier, 'label' => $this->labelOf(record: $record)];
			}
		}

		return $out;
	}//end suggest()

	/**
	 * One authoritative read by the registry's own identifier.
	 *
	 * @param string              $identifier The registry identifier.
	 * @param array<string,mixed> $config     Declared configuration; `source` overrides the slug.
	 *
	 * @return array<string,mixed> The record as the registry holds it.
	 *
	 * @throws SourceUnreachableException When the registry answers no record for the identifier.
	 *
	 * @spec openspec/changes/brk-woz-property-sources/specs/registry-field-source/spec.md#requirement-brk-and-woz-bind-to-their-hal-registries-req-rfs-009
	 */
	public function resolve(string $identifier, array $config = []): array {
		$body = $this->gateway->read(
			$this->id(),
			$this->slugOf(config: $config),
			$this->collection() . '/' . rawurlencode($identifier)
		);

		if ((string)($body[$this->identifierField()] ?? '') !== $identifier) {
			throw new SourceUnreachableException(
				providerId: $this->id(),
				message: sprintf('The %s registry returned no record for "%s".', $this->id(), $identifier)
			);
		}

		return $body;
	}//end resolve()

	/**
	 * The source slug: the declared one, else the seeded one.
	 *
	 * @param array<string,mixed> $config Declared configuration.
	 *
	 * @return string The slug.
	 */
	private function slugOf(array $config): string {
		$declared = trim((string)($config['source'] ?? ''));
		if ($declared !== '') {
			return $declared;
		}

		return $this->sourceSlug();
	}//end slugOf()

	/**
	 * The records of a HAL search answer, under `_embedded.<collection>`.
	 *
	 * @param array<string,mixed> $body The decoded answer.
	 *
	 * @return array<int,array<string,mixed>> The records that are objects.
	 */
	private function embeddedRecords(array $body): array {
		$key  = ltrim($this->collection(), '/');
		$rows = $body['_embedded'][$key] ?? [];
		if (is_array($rows) === false) {
			return [];
		}

		return array_values(array_filter($rows, 'is_array'));
	}//end embeddedRecords()
}//end class
