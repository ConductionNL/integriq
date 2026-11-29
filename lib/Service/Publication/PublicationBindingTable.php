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

use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;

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
	 * Rows per page read.
	 */
	private const PAGE_SIZE = 500;

	/**
	 * Pages read at most, so a runaway table cannot stall a request.
	 */
	private const MAX_PAGES = 20;

	/**
	 * Constructor.
	 *
	 * @param ORObjectService $objectService OpenRegister's object service.
	 */
	public function __construct(
		private readonly ORObjectService $objectService,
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
		$rows = [];
		for ($page = 0; $page < self::MAX_PAGES; $page++) {
			// Unscoped: the bindings are admin configuration, read by integriq as the system.
			$result = $this->objectService->findAll(
				config: [
					'filters' => ['register' => self::REGISTER, 'schema' => $schema],
					'limit' => self::PAGE_SIZE,
					'offset' => ($page * self::PAGE_SIZE),
				],
				_rbac: false,
				_multitenancy: false
			);
			$entities = array_values((array)($result['results'] ?? $result));
			foreach ($entities as $entity) {
				if ($entity instanceof ObjectEntity === true && (((array)$entity->getObject())['isActive'] ?? true) !== false) {
					$rows[] = ((array)$entity->getObject() + ['id' => (string)$entity->getUuid()]);
				}
			}

			if (count($entities) < self::PAGE_SIZE) {
				break;
			}
		}//end for

		return $rows;

	}//end activeRows()
}//end class
