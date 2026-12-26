<?php

/**
 * BRK cadastral parcels, bound over the seeded brk source (Kadaster BRK Bevragen).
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

use OCA\Integriq\PropertySource\RegistrySourceGateway;

/**
 * A binding over a source that already exists, not a new client.
 *
 * @spec openspec/changes/brk-woz-property-sources/specs/registry-field-source/spec.md#requirement-brk-and-woz-bind-to-their-hal-registries-req-rfs-009
 */
class BrkPropertySource extends HalRecordPropertySource {
	/**
	 * Provider id a schema property names, and the slug of its seeded source.
	 */
	public const ID = 'brk';

	/**
	 * Constructor.
	 *
	 * @param RegistrySourceGateway $gateway The one way to reach a source.
	 */
	public function __construct(RegistrySourceGateway $gateway) {
		$registry = new HalRegistry(
			providerId: self::ID,
			label: 'BRK cadastral parcel',
			collection: '/kadastraalonroerendezaken',
			identifierField: 'identificatie'
		);
		parent::__construct(gateway: $gateway, registry: $registry);
	}//end __construct()

	/**
	 * The search a type-ahead query becomes, or null when it cannot be searched.
	 *
	 * @param string $query The partial query.
	 *
	 * @return array<string,string>|null The query parameters.
	 */
	protected function searchQuery(string $query): ?array {
		// A kadastrale aanduiding: municipality code, section and parcel number, for example "ASD04 K 1234".
		if (preg_match('/^([A-Z]{3}[0-9]{2})\s+([A-Z]{1,2})\s+([0-9]{1,5})$/', strtoupper($query), $parts) !== 1) {
			return null;
		}

		return ['kadastraleGemeenteCode' => $parts[1], 'sectie' => $parts[2], 'perceelnummer' => $parts[3]];
	}//end searchQuery()

	/**
	 * The label of a record in a suggestion.
	 *
	 * @param array<string,mixed> $record The record.
	 *
	 * @return string The label.
	 */
	protected function labelOf(array $record): string {
		return (string)($record['kadastraleAanduiding'] ?? $record['identificatie'] ?? '');
	}//end labelOf()
}//end class
