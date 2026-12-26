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
 * a HalRegistry names the collection and identifier field, and a subclass may add a search.
 *
 * @spec openspec/changes/brk-woz-property-sources/specs/registry-field-source/spec.md#requirement-brk-and-woz-bind-to-their-hal-registries-req-rfs-009
 */
class HalRecordPropertySource implements PropertySourceProviderInterface {
	/**
	 * Constructor.
	 *
	 * @param RegistrySourceGateway $gateway  The one way to reach a source.
	 * @param HalRegistry           $registry The registry this binding reads: id, slug, collection and identifier field.
	 */
	public function __construct(
		private readonly RegistrySourceGateway $gateway,
		private readonly HalRegistry $registry,
	) {
	}//end __construct()

	/**
	 * The provider id.
	 *
	 * @return string Provider id.
	 *
	 * @SuppressWarnings(PHPMD.ShortMethodName) id() is named by PropertySourceProviderInterface.
	 */
	public function id(): string {
		return $this->registry->providerId;
	}//end id()

	/**
	 * What this binding keys on and how fresh it keeps a value.
	 *
	 * @return array{id:string,label:string,identifier:string,stalenessBudget:int,listShaped:bool}
	 */
	public function describe(): array {
		return [
			'id' => $this->registry->providerId,
			'label' => $this->registry->label,
			'identifier' => $this->registry->identifierField,
			'stalenessBudget' => HalRegistry::STALENESS_BUDGET,
			'listShaped' => false,
		];
	}//end describe()

	/**
	 * The search query a type-ahead query becomes, or null when the registry cannot search it.
	 *
	 * @param string $query The partial query.
	 *
	 * @return array<string,string>|null The query parameters; this default searches nothing.
	 *
	 * @SuppressWarnings(PHPMD.UnusedFormalParameter) A subclass that can search reads it.
	 */
	protected function searchQuery(string $query): ?array {
		return null;
	}//end searchQuery()

	/**
	 * The label of a record in a suggestion.
	 *
	 * @param array<string,mixed> $record The record.
	 *
	 * @return string The label; this default is the identifier.
	 */
	protected function labelOf(array $record): string {
		return (string)($record[$this->registry->identifierField] ?? '');
	}//end labelOf()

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

		$body = $this->gateway->read($this->id(), $this->slugOf(config: $config), $this->registry->collection, $search);

		$out = [];
		foreach ($this->embeddedRecords(body: $body) as $record) {
			$identifier = (string)($record[$this->registry->identifierField] ?? '');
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
			$this->registry->collection . '/' . rawurlencode($identifier)
		);

		if ((string)($body[$this->registry->identifierField] ?? '') !== $identifier) {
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

		return $this->registry->providerId;
	}//end slugOf()

	/**
	 * The records of a HAL search answer, under `_embedded.<collection>`.
	 *
	 * @param array<string,mixed> $body The decoded answer.
	 *
	 * @return array<int,array<string,mixed>> The records that are objects.
	 */
	private function embeddedRecords(array $body): array {
		$key  = ltrim($this->registry->collection, '/');
		$rows = $body['_embedded'][$key] ?? [];
		if (is_array($rows) === false) {
			return [];
		}

		return array_values(array_filter($rows, 'is_array'));
	}//end embeddedRecords()
}//end class
