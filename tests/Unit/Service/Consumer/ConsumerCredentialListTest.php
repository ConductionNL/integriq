<?php

/**
 * Unit tests for ConsumerCredentialList: the raw consumer read, the stored
 * list, and adding or removing one entry in system context.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\Service\Consumer
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * @link https://conduction.nl
 *
 * @spec openspec/changes/archive/2026-11-26-access-consumer-credentials/specs/consumer-management/spec.md#requirement-a-consumer-holds-several-credentials-and-no-plaintext-key-req-cred-001
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\Service\Consumer;

use OCA\Integriq\Service\Consumer\ConsumerCredentialList;
use OCA\Integriq\Service\Consumer\ConsumerCredentials;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectFindOptions;
use OCA\OpenRegister\Kernel\Contracts\Value\ObjectSaveOptions;
use OCA\OpenRegister\Service\ObjectService;
use OCP\AppFramework\Db\DoesNotExistException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * A consumer's credentials list.
 */
#[CoversClass(ConsumerCredentialList::class)]
final class ConsumerCredentialListTest extends TestCase {

	/**
	 * Saves made, as [data, uuid, register, schema, rbac, multitenancy].
	 *
	 * @var array<int, array<int, mixed>>
	 */
	private array $saves = [];

	/**
	 * A consumer entity.
	 *
	 * @param array<string, mixed> $data Its data.
	 *
	 * @return ObjectEntity
	 */
	private static function consumer(array $data): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid('c-1');
		$entity->setObject($data);

		return $entity;
	}//end consumer()

	/**
	 * An object service whose save records, or throws.
	 *
	 * @param bool $fails Whether the save throws.
	 *
	 * @return ObjectService
	 */
	private function savingObjects(bool $fails = false): ObjectService {
		$objects = $this->createMock(ObjectService::class);
		$objects->method('saveObject')->willReturnCallback(
			function ($object, ObjectSaveOptions $options, bool $_rbac = true, bool $_multitenancy = true) use ($fails): ObjectEntity {
				if ($fails === true) {
					throw new RuntimeException('database down');
				}

				$this->saves[] = [$object, $options->uuid, $options->target->register, $options->target->schema, $_rbac, $_multitenancy];
				return new ObjectEntity();
			}
		);

		return $objects;
	}//end savingObjects()

	/**
	 * The consumer is read raw, in system context, and returned.
	 *
	 * @return void
	 */
	public function testTheConsumerIsReadRawInSystemContext(): void {
		$stored = self::consumer(data: ['name' => 'partner']);
		$objects = $this->createMock(ObjectService::class);
		$objects->expects($this->once())->method('find')->willReturnCallback(
			function ($id, ?ObjectFindOptions $options = null, bool $_rbac = true, bool $_multitenancy = true) use ($stored): ObjectEntity {
				$this->assertSame('c-1', $id);
				$this->assertSame(['integriq', 'consumer', false], [$options?->register, $options?->schema, $options?->render]);
				$this->assertFalse($_rbac);
				$this->assertFalse($_multitenancy);
				return $stored;
			}
		);

		$this->assertSame($stored, (new ConsumerCredentialList(objectService: $objects))->consumer(id: 'c-1'));
	}//end testTheConsumerIsReadRawInSystemContext()

	/**
	 * A missing consumer, or no object, is null.
	 *
	 * @return void
	 */
	public function testAMissingOrEmptyConsumerIsNull(): void {
		$missing = $this->createMock(ObjectService::class);
		$missing->method('find')->willThrowException(new DoesNotExistException('gone'));
		$this->assertNull((new ConsumerCredentialList(objectService: $missing))->consumer(id: 'c-1'));

		$none = $this->createMock(ObjectService::class);
		$none->method('find')->willReturn(null);
		$this->assertNull((new ConsumerCredentialList(objectService: $none))->consumer(id: 'c-1'));
	}//end testAMissingOrEmptyConsumerIsNull()

	/**
	 * The entries are the stored objects, renumbered; anything else is dropped.
	 *
	 * @return void
	 */
	public function testEntriesKeepOnlyObjects(): void {
		$list = new ConsumerCredentialList(objectService: $this->createMock(ObjectService::class));

		$this->assertSame([['id' => 'a'], ['id' => 'b']], $list->entries(data: [ConsumerCredentials::FIELD => [5 => ['id' => 'a'], 6 => 'junk', 7 => null, 8 => ['id' => 'b']]]));
		$this->assertSame([], $list->entries(data: []));
		$this->assertSame([], $list->entries(data: [ConsumerCredentials::FIELD => 'not a list']));
	}//end testEntriesKeepOnlyObjects()

	/**
	 * Adding appends to the cleaned list and saves the whole consumer in system context.
	 *
	 * @return void
	 */
	public function testAddAppendsAndSaves(): void {
		$consumer = self::consumer(data: ['name' => 'partner', ConsumerCredentials::FIELD => [['id' => 'a'], 'junk']]);

		$this->assertTrue((new ConsumerCredentialList(objectService: $this->savingObjects()))->add(consumer: $consumer, entry: ['id' => 'b']));

		$this->assertSame(
			[[['name' => 'partner', ConsumerCredentials::FIELD => [['id' => 'a'], ['id' => 'b']]], 'c-1', 'integriq', 'consumer', false, false]],
			$this->saves
		);
	}//end testAddAppendsAndSaves()

	/**
	 * A failed save is reported as false.
	 *
	 * @return void
	 */
	public function testAFailedSaveIsFalse(): void {
		$consumer = self::consumer(data: [ConsumerCredentials::FIELD => [['id' => 'a']]]);
		$list = new ConsumerCredentialList(objectService: $this->savingObjects(fails: true));

		$this->assertFalse($list->add(consumer: $consumer, entry: ['id' => 'b']));
		$this->assertFalse($list->remove(consumer: $consumer, credentialId: 'a'));
	}//end testAFailedSaveIsFalse()

	/**
	 * Removing drops the one entry and saves; an unknown id saves nothing and is null.
	 *
	 * @return void
	 */
	public function testRemoveDropsTheEntry(): void {
		$consumer = self::consumer(data: ['name' => 'p', ConsumerCredentials::FIELD => [['id' => 'a'], ['id' => 'b'], ['label' => 'no id']]]);
		$list = new ConsumerCredentialList(objectService: $this->savingObjects());

		$this->assertNull($list->remove(consumer: $consumer, credentialId: 'zzz'));
		$this->assertSame([], $this->saves);

		$this->assertTrue($list->remove(consumer: $consumer, credentialId: 'a'));
		$this->assertCount(1, $this->saves);
		$this->assertSame(['name' => 'p', ConsumerCredentials::FIELD => [['id' => 'b'], ['label' => 'no id']]], $this->saves[0][0]);
	}//end testRemoveDropsTheEntry()
}//end class
