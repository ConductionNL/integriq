<?php

/**
 * WOZ objects and their values, bound over the seeded woz source (WOZ Bevragen).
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
 * @spec openspec/specs/registry-field-source/spec.md#requirement-brk-and-woz-bind-to-their-hal-registries-req-rfs-009
 * @spec openspec/changes/outside-clients-to-integriq/specs/registry-field-source/spec.md#requirement-a-woz-search-takes-an-address
 */
class WozPropertySource extends HalRecordPropertySource {
	/**
	 * The label of a record in a suggestion.
	 *
	 * @param array<string,mixed> $record The record.
	 *
	 * @return string The label.
	 */
	protected function labelOf(array $record): string {
		$address = $record['adressen'][0] ?? null;
		if (is_array($address) === true && isset($address['straatnaam'], $address['huisnummer']) === true) {
			return trim($address['straatnaam'] . ' ' . $address['huisnummer'] . ' ' . (string)($address['woonplaatsnaam'] ?? ''));
		}

		return (string)($record['wozobjectnummer'] ?? '');
	}//end labelOf()

	/**
	 * The search a type-ahead query becomes, or null when it cannot be searched.
	 *
	 * @param string $query The partial query.
	 *
	 * @return array<string,string>|null The query parameters.
	 */
	protected function searchQuery(string $query): ?array {
		$query = strtoupper(trim($query));

		// A BAG nummeraanduiding identification: sixteen digits.
		if (preg_match('/^[0-9]{16}$/', $query) === 1) {
			return ['nummeraanduidingIdentificatie' => $query];
		}

		return $this->addressQuery(query: $query);
	}//end searchQuery()

	/**
	 * The WOZ Bevragen parameters of an address query, or null when it is not one.
	 *
	 * A postcode and house number, optionally a house letter (directly or after a
	 * space) and an addition after a space or hyphen: "3904 JB 119a-2", "3904JB 119 A".
	 *
	 * @param string $query The trimmed, upper-cased query.
	 *
	 * @return array<string,string>|null The query parameters.
	 *
	 * @spec openspec/changes/outside-clients-to-integriq/specs/registry-field-source/spec.md#requirement-a-woz-search-takes-an-address
	 */
	private function addressQuery(string $query): ?array {
		$pattern = '/^([1-9][0-9]{3})\s?([A-Z]{2})\s+([0-9]{1,5})(?:\s?([A-Z]))?(?:[\s-]([A-Z0-9]{1,4}))?$/';
		if (preg_match($pattern, $query, $parts) !== 1) {
			return null;
		}

		$optional = ['huisletter' => ($parts[4] ?? ''), 'huisnummertoevoeging' => ($parts[5] ?? '')];

		return array_merge(
			['postcode' => $parts[1] . $parts[2], 'huisnummer' => $parts[3]],
			array_filter($optional, static fn (string $value): bool => $value !== '')
		);
	}//end addressQuery()

	/**
	 * Constructor.
	 *
	 * @param RegistrySourceGateway $gateway The one way to reach a source.
	 */
	public function __construct(RegistrySourceGateway $gateway) {
		$registry = new HalRegistry(providerId: self::ID, label: 'WOZ object', collection: '/wozobjecten', identifierField: 'wozobjectnummer');
		parent::__construct(gateway: $gateway, registry: $registry);
	}//end __construct()

	/**
	 * Provider id a schema property names, and the slug of its seeded source.
	 */
	public const ID = 'woz';
}//end class
