<?php

/**
 * Object event synchronisation listeners Unit Tests
 *
 * @category Tests
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-License-Identifier: EUPL-1.2
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 *
 * @link https://conduction.nl
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\ObjectCreatedEventListener;
use OCA\Integriq\EventListener\ObjectDeletedEventListener;
use OCA\Integriq\EventListener\ObjectUpdatedEventListener;
use OCA\Integriq\EventListener\Synchronization\SyncedPairIndex;
use OCA\Integriq\EventListener\Synchronization\FollowedObjectSync;
use OCA\Integriq\BackgroundJob\ObjectSyncDeferral;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use OCA\Integriq\Tests\Support\FunctionShadow;

/**
 * Each object listener queues its own event's object with its own mutation type and ignores every other event.
 */
#[CoversClass(\OCA\Integriq\EventListener\ObjectCreatedEventListener::class)]
#[CoversClass(\OCA\Integriq\EventListener\ObjectUpdatedEventListener::class)]
#[CoversClass(\OCA\Integriq\EventListener\ObjectDeletedEventListener::class)]
#[CoversClass(FollowedObjectSync::class)]
class ObjectEventSynchronizationListenersTest extends TestCase {

	private ObjectSyncDeferral&MockObject $sync;

	private SyncedPairIndex&MockObject $pairs;

	protected function setUp(): void {
		$this->sync = $this->createMock(ObjectSyncDeferral::class);
		$this->pairs = $this->createMock(SyncedPairIndex::class);
		$this->pairs->method('follows')->willReturn(true);
	}//end setUp()

	/**
	 * An object with a uuid.
	 *
	 * @param string $uuid The uuid.
	 *
	 * @return ObjectEntity
	 */
	private function object(string $uuid): ObjectEntity {
		$object = new ObjectEntity();
		$object->setUuid($uuid);
		return $object;
	}//end object()

	public function testACreatedObjectIsSynchronisedAsACreate(): void {
		$object = $this->object('o-1');
		$this->sync->expects($this->once())->method('queue')->with($object, 'create');

		(new ObjectCreatedEventListener(new FollowedObjectSync($this->sync, $this->pairs)))->handle(new ObjectCreatedEvent($object));
	}//end testACreatedObjectIsSynchronisedAsACreate()

	public function testAnUpdatedObjectIsSynchronisedAsAnUpdateOfItsNewState(): void {
		$new = $this->object('o-new');
		$old = $this->object('o-old');
		$this->sync->expects($this->once())->method('queue')->with($new, 'update');

		(new ObjectUpdatedEventListener(new FollowedObjectSync($this->sync, $this->pairs)))->handle(new ObjectUpdatedEvent($new, $old));
	}//end testAnUpdatedObjectIsSynchronisedAsAnUpdateOfItsNewState()

	public function testADeletedObjectIsSynchronisedAsADelete(): void {
		$object = $this->object('o-2');
		$this->sync->expects($this->once())->method('queue')->with($object, 'delete');

		(new ObjectDeletedEventListener(new FollowedObjectSync($this->sync, $this->pairs)))->handle(new ObjectDeletedEvent($object));
	}//end testADeletedObjectIsSynchronisedAsADelete()

	public function testEachListenerIgnoresEveryOtherEvent(): void {
		$this->sync->expects($this->never())->method('queue');
		$object = $this->object('o-3');

		(new ObjectCreatedEventListener(new FollowedObjectSync($this->sync, $this->pairs)))->handle(new ObjectUpdatedEvent($object));
		(new ObjectCreatedEventListener(new FollowedObjectSync($this->sync, $this->pairs)))->handle(new Event());
		(new ObjectUpdatedEventListener(new FollowedObjectSync($this->sync, $this->pairs)))->handle(new ObjectCreatedEvent($object));
		(new ObjectUpdatedEventListener(new FollowedObjectSync($this->sync, $this->pairs)))->handle(new ObjectDeletedEvent($object));
		(new ObjectDeletedEventListener(new FollowedObjectSync($this->sync, $this->pairs)))->handle(new ObjectCreatedEvent($object));
		(new ObjectDeletedEventListener(new FollowedObjectSync($this->sync, $this->pairs)))->handle(new Event());
	}//end testEachListenerIgnoresEveryOtherEvent()

	public function testAnObjectNoSynchronizationFollowsIsLeftAloneOnEveryWrite(): void {
		$pairs = $this->createMock(SyncedPairIndex::class);
		$pairs->expects($this->exactly(3))->method('follows')->with('4', '12')->willReturn(false);
		$pairs->expects($this->never())->method('forget');
		$this->sync->expects($this->never())->method('queue');
		$object = $this->object('o-5');
		$object->setRegister('4');
		$object->setSchema('12');
		$object->setObject(['title' => 'An embed token']);

		(new ObjectCreatedEventListener(new FollowedObjectSync($this->sync, $pairs)))->handle(new ObjectCreatedEvent($object));
		(new ObjectUpdatedEventListener(new FollowedObjectSync($this->sync, $pairs)))->handle(new ObjectUpdatedEvent($object, $object));
		(new ObjectDeletedEventListener(new FollowedObjectSync($this->sync, $pairs)))->handle(new ObjectDeletedEvent($object));
	}//end testAnObjectNoSynchronizationFollowsIsLeftAloneOnEveryWrite()

	public function testASavedOrDeletedSynchronizationDropsTheCachedPairs(): void {
		$pairs = $this->createMock(SyncedPairIndex::class);
		$pairs->expects($this->exactly(3))->method('isSynchronization')
			->with(['sourceType' => 'register/schema', 'targetType' => 'api', 'sourceId' => '4/12'])
			->willReturn(true);
		$pairs->expects($this->exactly(3))->method('forget');
		$pairs->method('follows')->willReturn(false);
		$object = $this->object('sync-1');
		$object->setObject(['sourceType' => 'register/schema', 'targetType' => 'api', 'sourceId' => '4/12']);

		(new ObjectCreatedEventListener(new FollowedObjectSync($this->sync, $pairs)))->handle(new ObjectCreatedEvent($object));
		(new ObjectUpdatedEventListener(new FollowedObjectSync($this->sync, $pairs)))->handle(new ObjectUpdatedEvent($object, $object));
		(new ObjectDeletedEventListener(new FollowedObjectSync($this->sync, $pairs)))->handle(new ObjectDeletedEvent($object));
	}//end testASavedOrDeletedSynchronizationDropsTheCachedPairs()

	protected function tearDown(): void {
		FunctionShadow::reset();
		parent::tearDown();
	}//end tearDown()

	public function testAnEventWithoutAnObjectAccessorIsNotSynchronised(): void {
		$this->sync->expects($this->never())->method('queue');
		$asked = [];
		FunctionShadow::override('method_exists', static function (array $args, callable $real) use (&$asked): bool {
			if (in_array($args[1], ['getObject', 'getNewObject'], true) === true) {
				$asked[] = $args[1];
				return false;
			}

			return $real(...$args);
		});
		$object = $this->object('o-4');

		(new ObjectCreatedEventListener(new FollowedObjectSync($this->sync, $this->pairs)))->handle(new ObjectCreatedEvent($object));
		(new ObjectUpdatedEventListener(new FollowedObjectSync($this->sync, $this->pairs)))->handle(new ObjectUpdatedEvent($object, $object));
		(new ObjectDeletedEventListener(new FollowedObjectSync($this->sync, $this->pairs)))->handle(new ObjectDeletedEvent($object));

		$this->assertSame(['getObject', 'getNewObject', 'getObject'], $asked);
	}//end testAnEventWithoutAnObjectAccessorIsNotSynchronised()
}//end class
