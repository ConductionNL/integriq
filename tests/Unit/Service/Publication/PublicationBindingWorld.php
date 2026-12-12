<?php

/**
 * A stored world of binding rows behind OpenRegister's ObjectService.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Publication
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

namespace OCA\Integriq\Tests\Unit\Service\Publication;

use OCA\Integriq\Service\Publication\EngineObjectReader;
use OCA\Integriq\Service\Publication\PublicationBindingTable;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;

/**
 * Rows per schema, answered by findAll() on the schema filter it is asked for.
 */
trait PublicationBindingWorld {

	/**
	 * Stored rows per schema slug.
	 *
	 * @var array<string, list<ObjectEntity>>
	 */
	private array $stored = [];

	/**
	 * The findAll() calls made, in order.
	 *
	 * @var list<array<string, mixed>>
	 */
	private array $reads = [];

	/**
	 * Store a row.
	 *
	 * @param string              $schema The schema slug.
	 * @param string              $uuid   The row's uuid.
	 * @param array<string,mixed> $data   The row.
	 *
	 * @return ObjectEntity
	 */
	private function store(string $schema, string $uuid, array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setRegister(1);
		$entity->setSchema(2);
		$entity->setObject($data);
		$this->stored[$schema][] = $entity;

		return $entity;
	}//end store()

	/**
	 * A table over the stored rows.
	 *
	 * @return PublicationBindingTable
	 */
	private function table(): PublicationBindingTable {
		$objectService = $this->getMockBuilder(className: ORObjectService::class)->disableOriginalConstructor()->getMock();
		$objectService->method('findAll')->willReturnCallback(
			function (array $config = [], bool $rbac = true, bool $multitenancy = true): array {
				$this->reads[] = ['config' => $config, '_rbac' => $rbac, '_multitenancy' => $multitenancy];
				$schema = (string)($config['filters']['schema'] ?? '');

				return ['results' => ($this->stored[$schema] ?? [])];
			}
		);

		return new PublicationBindingTable(reader: new EngineObjectReader(objectService: $objectService));
	}//end table()
}//end trait
