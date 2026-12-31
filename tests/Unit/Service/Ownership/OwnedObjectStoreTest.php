<?php

/**
 * Unit tests for OwnedObjectStore.
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 */

declare(strict_types=1);

// phpcs:disable CustomSniffs.Functions.NamedParameters.RequireNamedParameters -- PHPUnit mock helpers use positional args.

namespace OCA\Integriq\Tests\Unit\Service\Ownership;

use OCA\Integriq\Service\Ownership\LocalDeleteGuardInterface;
use OCA\Integriq\Service\Ownership\OwnedObjectStore;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectDeletion;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService as OrObjectService;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * The read and the guarded delete of the object behind an ownership answer.
 */
class OwnedObjectStoreTest extends TestCase {

	/**
	 * A found object returns its data.
	 *
	 * @return void
	 */
	public function testReadReturnsTheObjectsData(): void {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getObject')->willReturn(['title' => 'A']);
		$service = $this->createMock(OrObjectService::class);
		$service->method('find')->willReturn($entity);

		$this->assertSame(expected: ['title' => 'A'], actual: (new OwnedObjectStore(objectService: $service))->read(id: 'u1', register: 'r', schema: 's'));
	}//end testReadReturnsTheObjectsData()

	/**
	 * A missing object or a failing lookup reads as empty.
	 *
	 * @return void
	 */
	public function testReadIsEmptyWhenTheObjectCannotBeRead(): void {
		$missing = $this->createMock(OrObjectService::class);
		$missing->method('find')->willReturn(null);
		$failing = $this->createMock(OrObjectService::class);
		$failing->method('find')->willThrowException(new RuntimeException('no'));

		$this->assertSame(expected: [], actual: (new OwnedObjectStore(objectService: $missing))->read(id: 'u1', register: 'r', schema: 's'));
		$this->assertSame(expected: [], actual: (new OwnedObjectStore(objectService: $failing))->read(id: 'u1', register: 'r', schema: 's'));
	}//end testReadIsEmptyWhenTheObjectCannotBeRead()

	/**
	 * Without an override the object is only deleted.
	 *
	 * @return void
	 */
	public function testDeleteWithoutOverrideSavesNothing(): void {
		$service = $this->createMock(OrObjectService::class);
		$service->expects($this->never())->method('saveObject');
		$service->expects($this->once())->method('deleteObject')
			->with($this->callback(static fn (ObjectDeletion $d): bool => $d->uuid === 'u1'));

		(new OwnedObjectStore(objectService: $service))->delete(id: 'u1', register: 'r', schema: 's', override: null);
	}//end testDeleteWithoutOverrideSavesNothing()

	/**
	 * An override is written onto the object before it is deleted.
	 *
	 * @return void
	 */
	public function testDeleteWritesTheOverrideFirst(): void {
		$entity = $this->createMock(ObjectEntity::class);
		$entity->method('getObject')->willReturn(['title' => 'A']);
		$calls   = [];
		$service = $this->createMock(OrObjectService::class);
		$service->method('find')->willReturn($entity);
		$service->expects($this->once())->method('saveObject')
			->willReturnCallback(function (array $object, ObjectSaveOptions $options) use (&$calls) {
				$calls[] = 'save';
				$this->assertSame(expected: ['by' => 'alice'], actual: $object[LocalDeleteGuardInterface::OVERRIDE_KEY]);
				$this->assertSame(expected: 'A', actual: $object['title']);
				$this->assertSame(expected: 'u1', actual: $options->uuid);
				return $this->createMock(ObjectEntity::class);
			});
		$service->expects($this->once())->method('deleteObject')
			->willReturnCallback(function () use (&$calls) {
				$calls[] = 'delete';
				return true;
			});

		(new OwnedObjectStore(objectService: $service))->delete(id: 'u1', register: 'r', schema: 's', override: ['by' => 'alice']);

		$this->assertSame(expected: ['save', 'delete'], actual: $calls);
	}//end testDeleteWritesTheOverrideFirst()
}//end class
