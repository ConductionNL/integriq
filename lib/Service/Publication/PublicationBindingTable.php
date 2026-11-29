<?php

/**
 * Integriq Publication Binding Table.
 *
 * Reads the `publication_category_binding` and `organisation_identifier_binding`
 * rows an administrator keeps in OpenRegister (change
 * publication-regime-mappings-from-decidiq). They are read as an engine read of
 * admin configuration: `_rbac` off, read only, the posture the DSO activity
 * table uses. The asking app never needs read rights on the tables.
 *
 * @category Service
 * @package  OCA\Integriq\Service\Publication
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Service\Publication;

use OCA\Integriq\Service\Object\EngineObjectReader;

/**
 * The active binding rows, and the one row a request matches.
 *
 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-an-object-type-is-bound-to-a-publication-category-req-woom-004
 */
class PublicationBindingTable {

	/**
	 * The register the bindings live in.
	 */
	public const REGISTER = 'integriq';

	/**
	 * The schema binding an object type to a publication category.
	 */
	public const SCHEMA_CATEGORY = 'publication_category_binding';

	/**
	 * The schema binding a governance body to its organisation identifier.
	 */
	public const SCHEMA_IDENTIFIER = 'organisation_identifier_binding';

	/**
	 * Constructor.
	 *
	 * @param EngineObjectReader $reader Reads the binding schemas as the system.
	 */
	public function __construct(
		private readonly EngineObjectReader $reader,
	) {

	}//end __construct()

	/**
	 * The active category binding for an object, or null when none matches.
	 *
	 * A row that names a discriminator matches only when the object's payload
	 * carries that value (and, when the row also names a schema, only for that
	 * schema). Such a row wins over a row that names the schema alone, so a
	 * schema holding several publishable types can bind each one.
	 *
	 * @param string              $schema The object's schema slug.
	 * @param array<string,mixed> $object The object's payload.
	 *
	 * @return array<string,mixed>|null The row, with its uuid as `id`.
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-an-object-type-is-bound-to-a-publication-category-req-woom-004
	 */
	public function categoryFor(string $schema, array $object): ?array {
		$bySchema = null;
		foreach ($this->activeRows(schema: self::SCHEMA_CATEGORY) as $row) {
			$rowSchema = trim((string)($row['objectSchema'] ?? ''));
			if ($rowSchema !== '' && $rowSchema !== $schema) {
				continue;
			}

			$field = trim((string)($row['discriminatorField'] ?? ''));
			if ($field === '') {
				if ($rowSchema !== '') {
					$bySchema ??= $row;
				}

				continue;
			}

			if (array_key_exists($field, $object) === true && (string)$object[$field] === (string)($row['discriminatorValue'] ?? '')) {
				return $row;
			}
		}//end foreach

		return $bySchema;

	}//end categoryFor()

	/**
	 * The active identifier binding of a governance body, or null.
	 *
	 * @param string $body The body's reference.
	 *
	 * @return array<string,mixed>|null The row, with its uuid as `id`.
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-governance-body-is-bound-to-its-national-organisation-identifier-req-woom-005
	 */
	public function identifierFor(string $body): ?array {
		$body = trim($body);
		if ($body === '') {
			return null;
		}

		foreach ($this->activeRows(schema: self::SCHEMA_IDENTIFIER) as $row) {
			if (trim((string)($row['body'] ?? '')) === $body) {
				return $row;
			}
		}

		return null;

	}//end identifierFor()

	/**
	 * The active rows of one binding schema.
	 *
	 * @param string $schema One of the SCHEMA_* slugs.
	 *
	 * @return list<array<string,mixed>> The rows, each with its uuid as `id`.
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-an-object-type-is-bound-to-a-publication-category-req-woom-004
	 */
	public function activeRows(string $schema): array {
		return array_values(
			array_filter(
				$this->reader->rows(register: self::REGISTER, schema: $schema),
				static fn (array $row): bool => ($row['isActive'] ?? true) !== false
			)
		);

	}//end activeRows()
}//end class
