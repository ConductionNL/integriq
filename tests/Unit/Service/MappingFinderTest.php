<?php

/**
 * MappingFinder falls back from the id to the slug and then the reference.
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\MappingFinder;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * A slug lookup that fails does not stop the reference lookup.
 */
#[CoversClass(MappingFinder::class)]
final class MappingFinderTest extends TestCase {

	/**
	 * Id unknown, slug lookup failing: the reference still finds the mapping,
	 * scoped as the caller asked.
	 *
	 * @return void
	 */
	public function testAFailingSlugLookupFallsThroughToTheReference(): void {
		$mapping = new ObjectEntity();
		$mapping->setUuid('mapping-1');
		$objects = $this->createMock(ObjectService::class);
		$objects->method('find')->willThrowException(new DoesNotExistException('no such id'));
		$fields = [];
		$objects->expects($this->exactly(2))->method('findAll')->willReturnCallback(
			static function (array $config, bool $_rbac = true, bool $_multitenancy = true) use (&$fields, $mapping): array {
				TestCase::assertFalse($_rbac);
				TestCase::assertFalse($_multitenancy);
				$filters = $config['filters'];
				unset($filters['register'], $filters['schema']);
				$fields[] = array_key_first($filters);
				if (isset($filters['slug']) === true) {
					throw new DoesNotExistException('slug lookup failed');
				}

				return ['results' => [$mapping]];
			}
		);

		$this->assertSame($mapping, (new MappingFinder(objects: $objects))->find(reference: 'zaak-mapping', scoped: false));
		$this->assertSame(['slug', 'reference'], $fields);
	}//end testAFailingSlugLookupFallsThroughToTheReference()
}//end class
