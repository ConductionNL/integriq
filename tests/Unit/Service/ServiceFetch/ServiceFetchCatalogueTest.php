<?php

/**
 * Unit tests for ServiceFetchCatalogue: reading the fetches from OpenRegister.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\ServiceFetch
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 *
 * @spec openspec/changes/archive/2026-11-24-forms-service-fetch-for-apps/specs/service-fetch/spec.md#requirement-an-app-calls-a-service-fetch-with-inputs-and-gets-mapped-outputs-req-sf-002
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\ServiceFetch;

use OCA\Integriq\Service\ServiceFetch\ServiceFetchCatalogue;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Entities and plain rows are both fetches; a blank slug is never looked up.
 */
#[CoversClass(ServiceFetchCatalogue::class)]
final class ServiceFetchCatalogueTest extends TestCase {

	/**
	 * Entities become their object, arrays are kept, anything else is dropped,
	 * and the query is scoped to the register, schema and filters.
	 *
	 * @return void
	 */
	public function testEntitiesAndRowsAreBothFetches(): void {
		$entity = new ObjectEntity();
		$entity->setObject(['slug' => 'kvk']);
		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->once())->method('findAll')
			->with(['filters' => ['register' => 'integriq', 'schema' => 'serviceFetch', 'slug' => 'kvk'], 'limit' => 1000], false)
			->willReturn(['results' => [$entity, ['slug' => 'brp'], 'junk']]);

		$fetches = (new ServiceFetchCatalogue(objectService: $objects))->allFetches(filters: ['slug' => 'kvk']);

		$this->assertSame([['slug' => 'kvk'], ['slug' => 'brp']], $fetches);
	}//end testEntitiesAndRowsAreBothFetches()

	/**
	 * A blank slug is not looked up; an exact slug is answered from the rows.
	 *
	 * @return void
	 */
	public function testFetchBySlug(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->once())->method('findAll')->willReturn([['slug' => 'kvk-near'], ['slug' => 'kvk', 'title' => 'KvK']]);
		$catalogue = new ServiceFetchCatalogue(objectService: $objects);

		$this->assertNull($catalogue->fetchBySlug(slug: ''));
		$this->assertSame(['slug' => 'kvk', 'title' => 'KvK'], $catalogue->fetchBySlug(slug: 'kvk'));
	}//end testFetchBySlug()

	/**
	 * A list keeps only its objects; anything that is not a list is empty.
	 *
	 * @return void
	 */
	public function testListOf(): void {
		$catalogue = new ServiceFetchCatalogue(objectService: $this->createMock(ObjectService::class));

		$this->assertSame([], $catalogue->listOf(value: 'name'));
		$this->assertSame([], $catalogue->listOf(value: null));
		$this->assertSame([['name' => 'a'], ['name' => 'b']], $catalogue->listOf(value: ['x' => ['name' => 'a'], 3, ['name' => 'b']]));
	}//end testListOf()
}//end class
