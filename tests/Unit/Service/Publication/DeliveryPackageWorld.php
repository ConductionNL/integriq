<?php

/**
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Publication;

use OCA\Integriq\Service\Publication\DeliveryPackageBuild;
use OCA\Integriq\Service\Publication\EngineObjectReader;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as ORObjectService;
use RuntimeException;

/**
 * Governing-document versions held by uuid, and a build step reading them.
 * The uuid `broken` throws on read.
 */
trait DeliveryPackageWorld {

	/**
	 * The versions the register holds, by uuid.
	 *
	 * @var array<string, array<string,mixed>>
	 */
	private array $versions = [];

	/**
	 * The register and schema each read went to.
	 *
	 * @var list<array{string, string}>
	 */
	private array $reads = [];

	/**
	 * The build step over the held versions.
	 *
	 * @return DeliveryPackageBuild
	 */
	private function build(): DeliveryPackageBuild {
		$objectService = $this->getMockBuilder(className: ORObjectService::class)->disableOriginalConstructor()->getMock();
		$objectService->method('find')->willReturnCallback(
			function ($id, $options = null): ?ObjectEntity {
				$this->reads[] = [(string)$options?->register, (string)$options?->schema];
				if ($id === 'broken') {
					throw new RuntimeException('register down');
				}

				if (isset($this->versions[$id]) === false) {
					return null;
				}

				$entity = new ObjectEntity();
				$entity->setUuid($id);
				$entity->setObject($this->versions[$id]);

				return $entity;
			}
		);

		return new DeliveryPackageBuild(reader: new EngineObjectReader(objectService: $objectService));
	}//end build()

	/**
	 * Hold the given versions.
	 *
	 * @param array<string, array<string,mixed>> $versions The versions by uuid.
	 *
	 * @return void
	 */
	private function hold(array $versions): void {
		$this->versions = $versions;
	}//end hold()

}//end trait
