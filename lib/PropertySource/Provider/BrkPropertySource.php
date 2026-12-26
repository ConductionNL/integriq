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

/**
 * A binding over a source that already exists, not a new client.
 *
 * @SuppressWarnings(PHPMD.ShortMethodName) id() is named by PropertySourceProviderInterface.
 *
 * @spec openspec/changes/brk-woz-property-sources/specs/registry-field-source/spec.md#requirement-brk-and-woz-bind-to-their-hal-registries-req-rfs-009
 */
class BrkPropertySource extends HalRecordPropertySource {
	/**
	 * Provider id a schema property names.
	 */
	public const ID = 'brk';

	/**
	 * Slug of the seeded source this binding reads through.
	 */
	public const SOURCE_SLUG = 'brk';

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
			'label' => 'BRK cadastral parcel',
			'identifier' => 'identificatie',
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
		return '/kadastraalonroerendezaken';
	}//end collection()

	/**
	 * The field that holds a record's identifier.
	 *
	 * @return string The field.
	 */
	protected function identifierField(): string {
		return 'identificatie';
	}//end identifierField()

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
