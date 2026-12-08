<?php

/**
 * Integriq EngineObjectReader.
 *
 * Every object of one register schema, read page by page as the system.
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
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;

/**
 * An engine read of admin configuration: `_rbac` and multitenancy off, read
 * only. For tables integriq consults on behalf of a caller who has no read
 * rights on them, and never for data a user asked to see.
 *
 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-an-object-type-is-bound-to-a-publication-category-req-woom-004
 */
class EngineObjectReader {

	/**
	 * Objects per page.
	 */
	public const PAGE_SIZE = 500;

	/**
	 * Pages read at most, so a runaway table cannot stall a request.
	 */
	public const MAX_PAGES = 20;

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
	 * Every object of the schema, as data with its uuid under `id`.
	 *
	 * @param string $register The register slug.
	 * @param string $schema   The schema slug.
	 *
	 * @return list<array<string,mixed>>
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-an-object-type-is-bound-to-a-publication-category-req-woom-004
	 */
	public function rows(string $register, string $schema): array {
		$rows = [];
		$page = 0;
		do {
			$found = $this->page(register: $register, schema: $schema, page: $page);
			foreach ($found as $entity) {
				if ($entity instanceof ObjectEntity === true) {
					$rows[] = ((array)$entity->getObject() + ['id' => (string)$entity->getUuid()]);
				}
			}

			$page++;
			$full = (count($found) === self::PAGE_SIZE);
		} while ($full === true && $page < self::MAX_PAGES);

		return $rows;

	}//end rows()

	/**
	 * One object of one register schema by its uuid, or null when it is not there.
	 *
	 * @param string $register The register slug.
	 * @param string $schema   The schema slug.
	 * @param string $uuid     The object's uuid.
	 *
	 * @return array<string,mixed>|null The object's data with its `id`.
	 *
	 * @spec openspec/changes/publication-regime-mappings-from-decidiq/specs/woo-index-mapping/spec.md#requirement-a-delivery-package-carries-sealed-document-versions-to-the-national-register-req-woom-006
	 */
	public function one(string $register, string $schema, string $uuid): ?array {
		try {
			$entity = $this->objectService->find(
				id: $uuid,
				options: new ObjectFindOptions(register: $register, schema: $schema, render: false),
				_rbac: false,
				_multitenancy: false
			);
		} catch (\Throwable) {
			return null;
		}

		if ($entity instanceof ObjectEntity === false || (string)$entity->getUuid() !== $uuid) {
			return null;
		}

		return ((array)$entity->getObject() + ['id' => (string)$entity->getUuid()]);

	}//end one()

	/**
	 * One page of the schema's objects.
	 *
	 * @param string $register The register slug.
	 * @param string $schema   The schema slug.
	 * @param int    $page     The zero-based page.
	 *
	 * @return list<mixed>
	 */
	private function page(string $register, string $schema, int $page): array {
		$answer = $this->objectService->findAll(
			config: ['filters' => ['register' => $register, 'schema' => $schema], 'limit' => self::PAGE_SIZE, 'offset' => ($page * self::PAGE_SIZE)],
			_rbac: false,
			_multitenancy: false
		);

		return array_values((array)($answer['results'] ?? $answer));

	}//end page()
}//end class
