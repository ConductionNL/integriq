<?php

/**
 * Unit tests for BodyCaptureSourceStore.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Outbound\Call
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @spec openspec/specs/outbound-call-log/spec.md#requirement-an-administrator-opens-a-bounded-investigation-window-per-source-req-ocd-008
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Outbound\Call;

use OCA\Integriq\Outbound\Call\BodyCaptureSourceStore;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Reading and saving the source of an investigation window.
 */
class BodyCaptureSourceStoreTest extends TestCase {

	/**
	 * A source entity with a uuid.
	 *
	 * @param string $uuid The uuid.
	 *
	 * @return ObjectEntity
	 */
	private function source(string $uuid): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setObject(['name' => 'zgw-zaken']);
		return $entity;

	}//end source()

	/**
	 * The source is read from the integriq source schema without RBAC.
	 *
	 * @return void
	 */
	public function testFindReadsTheSourceFromTheSourceSchema(): void {
		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->once())->method('find')->willReturnCallback(
			function ($id, ObjectFindOptions $options, bool $_rbac) {
				$this->assertSame(expected: 'uuid-1', actual: $id);
				$this->assertSame(expected: 'integriq', actual: $options->register);
				$this->assertSame(expected: 'source', actual: $options->schema);
				$this->assertFalse($_rbac);
				return $this->source(uuid: 'uuid-1');
			}
		);

		$found = (new BodyCaptureSourceStore(objectService: $objects))->find(id: 'uuid-1');

		$this->assertInstanceOf(expected: ObjectEntity::class, actual: $found);
		$this->assertSame(expected: 'uuid-1', actual: $found->getUuid());

	}//end testFindReadsTheSourceFromTheSourceSchema()

	/**
	 * A source that does not exist, or a find that answers no entity, is null.
	 *
	 * @return void
	 */
	public function testAMissingSourceIsNull(): void {
		$throws = $this->createStub(ObjectService::class);
		$throws->method('find')->willThrowException(new DoesNotExistException('gone'));
		$this->assertNull((new BodyCaptureSourceStore(objectService: $throws))->find(id: 'uuid-1'));

		$nothing = $this->createStub(ObjectService::class);
		$nothing->method('find')->willReturn(null);
		$this->assertNull((new BodyCaptureSourceStore(objectService: $nothing))->find(id: 'uuid-1'));

	}//end testAMissingSourceIsNull()

	/**
	 * The save goes to the source's own uuid in the source schema, not silent,
	 * and answers the saved uuid.
	 *
	 * @return void
	 */
	public function testSaveWritesTheWindowToTheSameSourceThroughTheAuditedPath(): void {
		$data = ['name' => 'zgw-zaken', 'bodyCaptureUntil' => '2026-10-09T14:00:00+00:00'];
		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->once())->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options, bool $_rbac) use ($data) {
				$this->assertSame(expected: $data, actual: $object);
				$this->assertSame(expected: 'integriq', actual: $options->target->register);
				$this->assertSame(expected: 'source', actual: $options->target->schema);
				$this->assertSame(expected: 'uuid-1', actual: $options->uuid);
				$this->assertFalse((bool)($options->policy->silent ?? false));
				$this->assertFalse($_rbac);
				return $this->source(uuid: 'uuid-1');
			}
		);

		$uuid = (new BodyCaptureSourceStore(objectService: $objects))->save(source: $this->source(uuid: 'uuid-1'), data: $data);

		$this->assertSame(expected: 'uuid-1', actual: $uuid);

	}//end testSaveWritesTheWindowToTheSameSourceThroughTheAuditedPath()

	/**
	 * A save that throws answers null, so the caller can refuse with nothing changed.
	 *
	 * @return void
	 */
	public function testAFailedSaveIsNull(): void {
		$objects = $this->createStub(ObjectService::class);
		$objects->method('saveObject')->willThrowException(new RuntimeException('database unavailable'));

		$this->assertNull((new BodyCaptureSourceStore(objectService: $objects))->save(source: $this->source(uuid: 'uuid-1'), data: []));

	}//end testAFailedSaveIsNull()
}//end class
