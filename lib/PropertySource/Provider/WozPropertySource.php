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

/**
 * A binding over a source that already exists, not a new client.
 *
 * @SuppressWarnings(PHPMD.ShortMethodName) id() is named by PropertySourceProviderInterface.
 *
 * @spec openspec/changes/brk-woz-property-sources/specs/registry-field-source/spec.md#requirement-brk-and-woz-bind-to-their-hal-registries-req-rfs-009
 */
class WozPropertySource extends HalRecordPropertySource {
	/**
	 * Provider id a schema property names.
	 */
	public const ID = 'woz';

	/**
	 * Slug of the seeded source this binding reads through.
	 */
	public const SOURCE_SLUG = 'woz';

	/**
	 * Staleness budget in seconds.
	 */
	public const STALENESS_BUDGET = 86400;

	/**
	 * The provider id.
	 *
	 * @return string Provider id.
	 */
	public function id(): string {
		return self::ID;
	}//end id()

	/**
	 * What this binding keys on and how fresh it keeps a value.
	 *
	 * @return array{id:string,label:string,identifier:string,stalenessBudget:int,listShaped:bool}
	 */
	public function describe(): array {
		return [
			'id' => self::ID,
			'label' => 'WOZ object',
			'identifier' => 'wozobjectnummer',
			'stalenessBudget' => self::STALENESS_BUDGET,
			'listShaped' => false,
		];
	}//end describe()

	/**
	 * The seeded source slug.
	 *
	 * @return string The slug.
	 */
	protected function sourceSlug(): string {
		return self::SOURCE_SLUG;
	}//end sourceSlug()

	/**
	 * The registry's collection path.
	 *
	 * @return string The path.
	 */
	protected function collection(): string {
		return '/wozobjecten';
	}//end collection()

	/**
	 * The field that holds a record's identifier.
	 *
	 * @return string The field.
	 */
	protected function identifierField(): string {
		return 'wozobjectnummer';
	}//end identifierField()

	/**
	 * The search a type-ahead query becomes, or null when it cannot be searched.
	 *
	 * @param string $query The partial query.
	 *
	 * @return array<string,string>|null The query parameters.
	 */
	protected function searchQuery(string $query): ?array {
		// A BAG nummeraanduiding identification: sixteen digits.
		if (preg_match('/^[0-9]{16}$/', $query) !== 1) {
			return null;
		}

		return ['nummeraanduidingIdentificatie' => $query];
	}//end searchQuery()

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
}//end class
