<?php

/**
 * Unit tests for ConnectionStore's source and row lookups.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/connection-registry/spec.md#requirement-add-integration-links-a-source-and-probes-it-at-once-req-conn-007
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service;

use OCA\Integriq\Service\ConnectionStore;
use OCA\Integriq\Service\SystemWrite;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use OCA\Integriq\Tests\Support\LegacyObjectArgs;

/**
 * Lookups by uuid and slug, raw re-reads, creation and deletion.
 */
#[CoversClass(ConnectionStore::class)]
#[UsesClass(SystemWrite::class)]
class ConnectionStoreSourceTest extends TestCase {

	/**
	 * An object entity.
	 *
	 * @param string $uuid The uuid.
	 * @param array<string,mixed> $data The data.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $uuid, array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject($data);

		return $entity;
	}//end entity()

	/**
	 * An object service mock with the given methods.
	 *
	 * @param array<int,string> $methods The mocked methods.
	 *
	 * @return OrObjectService&MockObject
	 */
	private function objects(array $methods): OrObjectService&MockObject {
		return $this->getMockBuilder(className: OrObjectService::class)->disableOriginalConstructor()->onlyMethods($methods)->getMock();
	}//end objects()

	/**
	 * findRow returns the uuid and data of the row found.
	 *
	 * @return void
	 */
	public function testFindRowReturnsTheRow(): void {
		$objects = $this->objects(methods: ['find']);
		$objects->expects($this->once())->method('find')
			->with(...LegacyObjectArgs::with(method: 'find', expected: [
				'id' => 'r-1',
				'register' => 'integriq',
				'schema' => 'app_connection',
				'_rbac' => false,
				'_multitenancy' => false,
			]))
			->willReturn($this->entity(uuid: 'r-1', data: ['app' => 'dossiq']));

		$this->assertSame(
			expected: ['uuid' => 'r-1', 'data' => ['app' => 'dossiq']],
			actual: (new ConnectionStore(objectService: $objects))->findRow('r-1')
		);
	}//end testFindRowReturnsTheRow()

	/**
	 * findRows without an app filters on the schema only and skips non-entities.
	 *
	 * @return void
	 */
	public function testFindRowsWithoutAppTakesEveryEntity(): void {
		$objects = $this->objects(methods: ['findAll']);
		$objects->expects($this->once())->method('findAll')
			->with(['filters' => ['register' => 'integriq', 'schema' => 'app_connection'], 'limit' => 1000], false, false)
			->willReturn([$this->entity(uuid: 'a', data: ['app' => 'dossiq']), ['not' => 'an entity'], $this->entity(uuid: 'b', data: ['app' => 'shillinq'])]);

		$rows = (new ConnectionStore(objectService: $objects))->findRows();

		$this->assertSame(
			expected: [['uuid' => 'a', 'data' => ['app' => 'dossiq']], ['uuid' => 'b', 'data' => ['app' => 'shillinq']]],
			actual: $rows
		);
	}//end testFindRowsWithoutAppTakesEveryEntity()

	/**
	 * findSourceBySlug returns the first entity whose slug matches exactly.
	 *
	 * @return void
	 */
	public function testFindSourceBySlugMatchesTheSlugAgain(): void {
		$wanted = $this->entity(uuid: 's-2', data: ['slug' => 'zgw']);
		$objects = $this->objects(methods: ['findAll']);
		$objects->expects($this->once())->method('findAll')
			->with(['filters' => ['register' => 'integriq', 'schema' => 'source', 'slug' => 'zgw']], false, false)
			->willReturn(['results' => [$this->entity(uuid: 's-1', data: ['slug' => 'zgw-old']), $wanted]]);

		$this->assertSame(expected: $wanted, actual: (new ConnectionStore(objectService: $objects))->findSourceBySlug('zgw'));
	}//end testFindSourceBySlugMatchesTheSlugAgain()

	/**
	 * A seeded source carries its slug only as the object slug: the property
	 * lookup finds nothing, so the object slug is asked second.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/connection-registry/spec.md#requirement-add-integration-links-a-source-and-probes-it-at-once-req-conn-007
	 */
	public function testFindSourceBySlugFindsASeededSourceByItsObjectSlug(): void {
		$seeded = $this->entity(uuid: 's-3', data: ['name' => 'BRP']);
		$seeded->setSlug('brp-haalcentraal');
		$asked = [];
		$objects = $this->objects(methods: ['findAll']);
		$objects->expects($this->exactly(count: 2))->method('findAll')
			->willReturnCallback(function (array $config, bool $rbac, bool $multitenancy) use (&$asked, $seeded): array {
				$asked[] = [$config['filters'], $rbac, $multitenancy];
				if (isset($config['filters']['@self']) === true) {
					return ['results' => [$seeded]];
				}

				return ['results' => []];
			});

		$this->assertSame(expected: $seeded, actual: (new ConnectionStore(objectService: $objects))->findSourceBySlug('brp-haalcentraal'));
		$this->assertSame(
			expected: [
				[['register' => 'integriq', 'schema' => 'source', 'slug' => 'brp-haalcentraal'], false, false],
				[['register' => 'integriq', 'schema' => 'source', '@self' => ['slug' => 'brp-haalcentraal']], false, false],
			],
			actual: $asked
		);
	}//end testFindSourceBySlugFindsASeededSourceByItsObjectSlug()

	/**
	 * An object-slug hit for another slug is not taken.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/connection-registry/spec.md#requirement-add-integration-links-a-source-and-probes-it-at-once-req-conn-007
	 */
	public function testFindSourceBySlugIgnoresAnotherObjectSlug(): void {
		$other = $this->entity(uuid: 's-4', data: []);
		$other->setSlug('brp-other');
		$objects = $this->objects(methods: ['findAll']);
		$objects->method('findAll')->willReturnCallback(
			function (array $config) use ($other): array {
				if (isset($config['filters']['@self']) === true) {
					return ['results' => [$other]];
				}

				return ['results' => []];
			}
		);

		$this->assertNull(actual: (new ConnectionStore(objectService: $objects))->findSourceBySlug('brp-haalcentraal'));
	}//end testFindSourceBySlugIgnoresAnotherObjectSlug()

	/**
	 * findSourceBySlug answers null when nothing matches.
	 *
	 * @return void
	 */
	public function testFindSourceBySlugAnswersNullWithoutAMatch(): void {
		$objects = $this->objects(methods: ['findAll']);
		$objects->method('findAll')->willReturn(['results' => [$this->entity(uuid: 's-1', data: ['slug' => 'other'])]]);

		$this->assertNull((new ConnectionStore(objectService: $objects))->findSourceBySlug('zgw'));
	}//end testFindSourceBySlugAnswersNullWithoutAMatch()

	/**
	 * readSourceRaw re-reads unrendered by uuid and returns the raw entity.
	 *
	 * @return void
	 */
	public function testReadSourceRawReturnsTheUnrenderedSource(): void {
		$raw = $this->entity(uuid: 's-1', data: ['secret' => 'kept']);
		$objects = $this->objects(methods: ['find']);
		$objects->expects($this->once())->method('find')
			->with(...LegacyObjectArgs::with(method: 'find', expected: [
				'id' => 's-1',
				'register' => 'integriq',
				'schema' => 'source',
				'_rbac' => false,
				'_multitenancy' => false,
				'_render' => false,
			]))
			->willReturn($raw);

		$this->assertSame(
			expected: $raw,
			actual: (new ConnectionStore(objectService: $objects))->readSourceRaw($this->entity(uuid: 's-1', data: []))
		);
	}//end testReadSourceRawReturnsTheUnrenderedSource()

	/**
	 * readSourceRaw keeps the source passed in when the re-read fails or has no uuid.
	 *
	 * @return void
	 */
	public function testReadSourceRawFallsBackToTheSourceGiven(): void {
		$objects = $this->objects(methods: ['find']);
		$objects->expects($this->once())->method('find')->willThrowException(new \RuntimeException('down'));
		$store = new ConnectionStore(objectService: $objects);

		$given = $this->entity(uuid: 's-1', data: ['slug' => 'zgw']);
		$this->assertSame(expected: $given, actual: $store->readSourceRaw($given));

		$noUuid = new ObjectEntity();
		$this->assertSame(expected: $noUuid, actual: $store->readSourceRaw($noUuid));
	}//end testReadSourceRawFallsBackToTheSourceGiven()

	/**
	 * createSource saves the payload in the source schema.
	 *
	 * @return void
	 */
	public function testCreateSourceSavesInTheSourceSchema(): void {
		$created = $this->entity(uuid: 's-9', data: ['slug' => 'new']);
		$objects = $this->objects(methods: ['saveObject']);
		$objects->expects($this->once())->method('saveObject')
			->with(...LegacyObjectArgs::with(method: 'saveObject', expected: [
				'object' => ['slug' => 'new'],
				'register' => 'integriq',
				'schema' => 'source',
			]))
			->willReturn($created);

		$this->assertSame(expected: $created, actual: (new ConnectionStore(objectService: $objects))->createSource(['slug' => 'new']));
	}//end testCreateSourceSavesInTheSourceSchema()

	/**
	 * readSourceRaw keeps the source passed in when the re-read finds nothing.
	 *
	 * @return void
	 */
	public function testReadSourceRawKeepsTheSourceGivenWhenNothingIsFound(): void {
		$objects = $this->objects(methods: ['find']);
		$objects->expects($this->once())->method('find')->willReturn(null);

		$given = $this->entity(uuid: 's-1', data: ['slug' => 'zgw']);
		$this->assertSame(expected: $given, actual: (new ConnectionStore(objectService: $objects))->readSourceRaw($given));
	}//end testReadSourceRawKeepsTheSourceGivenWhenNothingIsFound()

	/**
	 * findSourceRaw reads the source unrendered and unscoped.
	 *
	 * @return void
	 */
	public function testFindSourceRawReadsTheUnrenderedSource(): void {
		$raw = $this->entity(uuid: 's-1', data: ['secret' => 'kept']);
		$objects = $this->objects(methods: ['find']);
		$objects->expects($this->once())->method('find')
			->with(...LegacyObjectArgs::with(method: 'find', expected: [
				'id' => 's-1',
				'register' => 'integriq',
				'schema' => 'source',
				'_rbac' => false,
				'_multitenancy' => false,
				'_render' => false,
			]))
			->willReturn($raw);

		$this->assertSame(expected: $raw, actual: (new ConnectionStore(objectService: $objects))->findSourceRaw('s-1'));
	}//end testFindSourceRawReadsTheUnrenderedSource()

	/**
	 * findSourceRaw answers null for a missing source, whether it throws or answers nothing.
	 *
	 * @return void
	 */
	public function testFindSourceRawIsNullForAMissingSource(): void {
		$objects = $this->objects(methods: ['find']);
		$objects->expects($this->exactly(2))->method('find')
			->willReturnOnConsecutiveCalls($this->throwException(new DoesNotExistException('gone')), null);
		$store = new ConnectionStore(objectService: $objects);

		$this->assertNull($store->findSourceRaw('s-1'));
		$this->assertNull($store->findSourceRaw('s-1'));
	}//end testFindSourceRawIsNullForAMissingSource()

	/**
	 * updateSource writes the changes over the raw source and merges the configuration key by key.
	 *
	 * @return void
	 */
	public function testUpdateSourceMergesTheChangesOverTheRawSource(): void {
		$raw = $this->entity(uuid: 's-1', data: [
			'slug' => 'zgw',
			'location' => 'https://old.example',
			'configuration' => ['apikey' => 'secret', 'timeout' => 10],
		]);
		$objects = $this->objects(methods: ['find', 'saveObject']);
		$objects->expects($this->once())->method('find')->willReturn($raw);
		$objects->expects($this->once())->method('saveObject')
			->with(...LegacyObjectArgs::with(method: 'saveObject', expected: [
				'object' => [
					'slug' => 'zgw',
					'location' => 'https://new.example',
					'configuration' => ['apikey' => 'secret', 'timeout' => 30, 'retries' => 2],
				],
				'register' => 'integriq',
				'schema' => 'source',
				'uuid' => 's-1',
			]))
			->willReturn($raw);

		(new ConnectionStore(objectService: $objects))->updateSource(
			's-1',
			['location' => 'https://new.example', 'configuration' => ['timeout' => 30, 'retries' => 2]]
		);
	}//end testUpdateSourceMergesTheChangesOverTheRawSource()

	/**
	 * updateSource without a configuration change keeps the stored configuration whole.
	 *
	 * @return void
	 */
	public function testUpdateSourceWithoutAConfigurationKeepsTheStoredOne(): void {
		$raw = $this->entity(uuid: 's-1', data: ['slug' => 'zgw', 'configuration' => ['apikey' => 'secret']]);
		$objects = $this->objects(methods: ['find', 'saveObject']);
		$objects->method('find')->willReturn($raw);
		$objects->expects($this->once())->method('saveObject')
			->with(...LegacyObjectArgs::with(method: 'saveObject', expected: [
				'object' => ['slug' => 'zgw-2', 'configuration' => ['apikey' => 'secret']],
				'register' => 'integriq',
				'schema' => 'source',
				'uuid' => 's-1',
			]))
			->willReturn($raw);

		(new ConnectionStore(objectService: $objects))->updateSource('s-1', ['slug' => 'zgw-2']);
	}//end testUpdateSourceWithoutAConfigurationKeepsTheStoredOne()

	/**
	 * updateSource refuses a source that does not exist and writes nothing.
	 *
	 * @return void
	 */
	public function testUpdateSourceRefusesAMissingSource(): void {
		$objects = $this->objects(methods: ['find', 'saveObject']);
		$objects->method('find')->willReturn(null);
		$objects->expects($this->never())->method('saveObject');

		$this->expectException(\RuntimeException::class);
		$this->expectExceptionMessage('The source s-404 does not exist');

		(new ConnectionStore(objectService: $objects))->updateSource('s-404', ['slug' => 'x']);
	}//end testUpdateSourceRefusesAMissingSource()

	/**
	 * saveSourceResidency writes the residency onto the source and keeps its other fields.
	 *
	 * @return void
	 */
	public function testSaveSourceResidencyWritesTheResidencyAndKeepsTheRest(): void {
		$source = $this->entity(uuid: 's-1', data: ['slug' => 'zgw', 'residency' => ['region' => 'old']]);
		$objects = $this->objects(methods: ['saveObject']);
		$objects->expects($this->once())->method('saveObject')
			->with(...LegacyObjectArgs::with(method: 'saveObject', expected: [
				'object' => ['slug' => 'zgw', 'residency' => ['region' => 'EU', 'basis' => 'contract']],
				'register' => 'integriq',
				'schema' => 'source',
				'uuid' => 's-1',
			]))
			->willReturn($source);

		(new ConnectionStore(objectService: $objects))->saveSourceResidency($source, ['region' => 'EU', 'basis' => 'contract']);
	}//end testSaveSourceResidencyWritesTheResidencyAndKeepsTheRest()

	/**
	 * delete removes the row from the connection schema.
	 *
	 * @return void
	 */
	public function testDeleteRemovesTheRow(): void {
		$objects = $this->objects(methods: ['deleteObject']);
		$objects->expects($this->once())->method('deleteObject')
			->with(...LegacyObjectArgs::with(method: 'deleteObject', expected: [
				'uuid' => 'r-1',
				'register' => 'integriq',
				'schema' => 'app_connection',
			]))
			->willReturn(true);

		(new ConnectionStore(objectService: $objects))->delete('r-1');
	}//end testDeleteRemovesTheRow()
}//end class
