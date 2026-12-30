<?php

/**
 * Unit tests for CloudEventListener.
 *
 * @category Test
 * @package  OCA\Integriq\Tests\Unit\EventListener
 *
 * @author    Conduction Development Team <info@conduction.nl>
 * @copyright 2026 Conduction B.V.
 * @license   EUPL-1.2 https://joinup.ec.europa.eu/collection/eupl/eupl-text-eupl-12
 *
 * SPDX-FileCopyrightText: 2026 Conduction B.V. <info@conduction.nl>
 * SPDX-License-Identifier: EUPL-1.2
 */

declare(strict_types=1);

namespace OCA\Integriq\Tests\Unit\EventListener;

use OCA\Integriq\EventListener\CloudEventListener;
use OCA\Integriq\EventListener\ActiveSubscriptionGate;
use OCA\Integriq\Service\Event\EventLoopGuard;
use OCA\Integriq\Service\EventService;
use OCA\OpenRegister\Db\ObjectEntity;
use OCA\OpenRegister\Event\ObjectCreatedEvent;
use OCA\OpenRegister\Event\ObjectDeletedEvent;
use OCA\OpenRegister\Event\ObjectUpdatedEvent;
use OCP\EventDispatcher\Event;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/**
 * Tests for the listener that forwards OR object lifecycle events into
 * EventService as CloudEvents.
 *
 * @spec openspec/changes/archive/2026-07-14-outbound-webhooks-activation/tasks.md#task-6
 * @spec openspec/changes/archive/2026-07-14-outbound-webhooks-activation/tasks.md#task-7
 * @spec openspec/changes/archive/2026-07-14-outbound-webhooks-activation/tasks.md#task-8
 * @spec openspec/changes/archive/2026-07-14-outbound-webhooks-activation/tasks.md#task-9
 */
class CloudEventListenerTest extends TestCase {

	/**
	 * Reset CloudEventListener's process-static self-schema id cache.
	 *
	 * The listener memoises the resolved ids in a static so the lookup costs one
	 * query per PHP worker rather than one per dispatched event. Without this
	 * reset the first test to resolve them fixes the value for every test that
	 * follows, and a test that mocks different ids silently asserts nothing.
	 *
	 * @return void
	 */
	protected function setUp(): void {
		parent::setUp();

		$ref = new \ReflectionClass(CloudEventListener::class);
		$prop = $ref->getProperty('selfSchemaIds');
		$prop->setAccessible(true);
		$prop->setValue(null, null);

	}//end setUp()

	/**
	 * Build an ObjectEntity with the given register/schema/uuid.
	 *
	 * Note: `$register` and `$schema` are NUMERIC IDS as strings, matching what
	 * `ObjectEntity::getRegister()`/`getSchema()` actually return. They are not
	 * slugs, and the self-reference guard compares ids.
	 *
	 * @param string $register The register id.
	 * @param string $schema The schema id.
	 * @param string $uuid The object uuid.
	 *
	 * @return ObjectEntity
	 */
	private function entity(string $register, string $schema, string $uuid = 'obj-uuid'): ObjectEntity {
		$entity = new ObjectEntity();
		$entity->setUuid($uuid);
		$entity->setRegister($register);
		$entity->setSchema($schema);
		$entity->setObject(['type' => $schema]);

		return $entity;
	}//end entity()

	/**
	 * A created event with a matching subscription (hasActiveSubscriptions
	 * true) on an ordinary (non-openconnector) object is forwarded.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events/spec.md#scenario-a-real-object-still-generates-exactly-one-cloudevent
	 */
	public function testForwardsCreatedEventWhenSubscriptionsExist(): void {
		$object = $this->entity('someapp', 'person');

		$eventService = $this->createMock(EventService::class);
		$eventService->method('hasActiveSubscriptions')->willReturn(true);
		$eventService->expects($this->once())
			->method('handleObjectCreated')
			->with($object);

		$listener = new CloudEventListener($eventService, $this->createMock(LoggerInterface::class), new EventLoopGuard());
		$listener->handle(new ObjectCreatedEvent($object));
	}//end testForwardsCreatedEventWhenSubscriptionsExist()

	/**
	 * REQ: the firehose gate — zero active subscriptions means zero work,
	 * for every event type.
	 *
	 * @return void
	 */
	public function testSkipsAllForwardingWhenNoActiveSubscriptions(): void {
		$object = $this->entity('someapp', 'person');

		$eventService = $this->createMock(EventService::class);
		$eventService->method('hasActiveSubscriptions')->willReturn(false);
		$eventService->expects($this->never())->method('handleObjectCreated');
		$eventService->expects($this->never())->method('handleObjectUpdated');
		$eventService->expects($this->never())->method('handleObjectDeleted');

		$listener = new CloudEventListener($eventService, $this->createMock(LoggerInterface::class), new EventLoopGuard());
		$listener->handle(new ObjectCreatedEvent($object));
		$listener->handle(new ObjectUpdatedEvent(newObject: $object, oldObject: $object));
		$listener->handle(new ObjectDeletedEvent($object));
	}//end testSkipsAllForwardingWhenNoActiveSubscriptions()

	/**
	 * With the cached gate, the listener asks the gate, not the subscriptions themselves.
	 *
	 * @return void
	 */
	public function testTheCachedGateAnswersInsteadOfAReadPerWrite(): void {
		$object = $this->entity('someapp', 'person');

		$eventService = $this->createMock(EventService::class);
		$eventService->expects($this->never())->method('hasActiveSubscriptions');
		$eventService->expects($this->never())->method('handleObjectCreated');
		$gate = $this->createMock(ActiveSubscriptionGate::class);
		$gate->method('isSubscription')->willReturn(false);
		$gate->expects($this->never())->method('forget');
		$gate->expects($this->exactly(3))->method('anyActive')->willReturn(false);

		$listener = new CloudEventListener($eventService, $this->createMock(LoggerInterface::class), new EventLoopGuard(), $gate);
		$listener->handle(new ObjectCreatedEvent($object));
		$listener->handle(new ObjectUpdatedEvent(newObject: $object, oldObject: $object));
		$listener->handle(new ObjectDeletedEvent($object));
	}//end testTheCachedGateAnswersInsteadOfAReadPerWrite()

	/**
	 * A saved event subscription drops the gate's cached answer before it is asked.
	 *
	 * @return void
	 */
	public function testASavedSubscriptionDropsTheCachedAnswer(): void {
		$object = $this->entity('integriq', 'event_subscription');
		$object->setObject(['sink' => 'https://hooks.example.org', 'protocol' => 'HTTP', 'status' => 'active']);

		$eventService = $this->createMock(EventService::class);
		$gate = $this->createMock(ActiveSubscriptionGate::class);
		$gate->expects($this->once())->method('isSubscription')
			->with(['sink' => 'https://hooks.example.org', 'protocol' => 'HTTP', 'status' => 'active'])
			->willReturn(true);
		$gate->expects($this->once())->method('forget');
		$gate->expects($this->once())->method('anyActive')->willReturn(false);

		$listener = new CloudEventListener($eventService, $this->createMock(LoggerInterface::class), new EventLoopGuard(), $gate);
		$listener->handle(new ObjectCreatedEvent($object));
	}//end testASavedSubscriptionDropsTheCachedAnswer()

	/**
	 * REQ: self-reference guard — an `event` object (openconnector register)
	 * must never be re-forwarded, or persisting it would recurse forever.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events/spec.md#scenario-a-generated-cloudevent-does-not-generate-another
	 */
	public function testSkipsSelfReferenceEventSchema(): void {
		// `ObjectEntity::getSchema()` returns a NUMERIC ID as a string, never a
		// slug, so the guard compares ids and resolves the slugs once through
		// EventService::getSelfSchemaIds(). An earlier revision of this test
		// built the entity with the slug 'event' and passed only because the
		// guard was comparing ids to slugs — i.e. never matching, which is the
		// defect that let one create produce 255 CloudEvents.
		$object = $this->entity('65', '25');

		$eventService = $this->createMock(EventService::class);
		$eventService->method('hasActiveSubscriptions')->willReturn(true);
		$eventService->method('getSelfSchemaIds')->willReturn(['25', '26']);
		$eventService->expects($this->never())->method('handleObjectCreated');

		$listener = new CloudEventListener($eventService, $this->createMock(LoggerInterface::class), new EventLoopGuard());
		$listener->handle(new ObjectCreatedEvent($object));
	}//end testSkipsSelfReferenceEventSchema()

	/**
	 * REQ: self-reference guard also covers `event_message` (status updates
	 * during delivery would otherwise recurse via ObjectUpdatedEvent too).
	 *
	 * @return void
	 */
	public function testSkipsSelfReferenceEventMessageSchema(): void {
		// '26' stands for the `event_message` schema id (see the sibling test).
		$object = $this->entity('65', '26');

		$eventService = $this->createMock(EventService::class);
		$eventService->method('hasActiveSubscriptions')->willReturn(true);
		$eventService->method('getSelfSchemaIds')->willReturn(['25', '26']);
		$eventService->expects($this->never())->method('handleObjectUpdated');

		$listener = new CloudEventListener($eventService, $this->createMock(LoggerInterface::class), new EventLoopGuard());
		$listener->handle(new ObjectUpdatedEvent(newObject: $object, oldObject: $object));
	}//end testSkipsSelfReferenceEventMessageSchema()

	/**
	 * An ordinary schema in the openconnector register (e.g. a `source` or
	 * `consumer` object) is NOT a self-reference and forwards normally.
	 *
	 * @return void
	 */
	public function testForwardsOpenconnectorObjectsThatAreNotSelfReferences(): void {
		$object = $this->entity('openconnector', 'source');

		$eventService = $this->createMock(EventService::class);
		$eventService->method('hasActiveSubscriptions')->willReturn(true);
		$eventService->expects($this->once())->method('handleObjectCreated')->with($object);

		$listener = new CloudEventListener($eventService, $this->createMock(LoggerInterface::class), new EventLoopGuard());
		$listener->handle(new ObjectCreatedEvent($object));
	}//end testForwardsOpenconnectorObjectsThatAreNotSelfReferences()

	/**
	 * REQ: a null previous-state (OR's ObjectUpdatedEvent declares
	 * getOldObject() nullable) must be skipped, not crash the listener.
	 *
	 * @return void
	 */
	public function testSkipsUpdatedEventWithNullOldObject(): void {
		$object = $this->entity('someapp', 'person');

		$eventService = $this->createMock(EventService::class);
		$eventService->method('hasActiveSubscriptions')->willReturn(true);
		$eventService->expects($this->never())->method('handleObjectUpdated');

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('warning');

		$listener = new CloudEventListener($eventService, $logger, new EventLoopGuard());
		$listener->handle(new ObjectUpdatedEvent(newObject: $object, oldObject: null));
	}//end testSkipsUpdatedEventWithNullOldObject()

	/**
	 * A well-formed updated event forwards both old and new state.
	 *
	 * @return void
	 */
	public function testForwardsUpdatedEventWithBothStates(): void {
		$oldObject = $this->entity('someapp', 'person', 'uuid-old');
		$newObject = $this->entity('someapp', 'person', 'uuid-old');

		$eventService = $this->createMock(EventService::class);
		$eventService->method('hasActiveSubscriptions')->willReturn(true);
		$eventService->expects($this->once())
			->method('handleObjectUpdated')
			->with($oldObject, $newObject);

		$listener = new CloudEventListener($eventService, $this->createMock(LoggerInterface::class), new EventLoopGuard());
		$listener->handle(new ObjectUpdatedEvent(newObject: $newObject, oldObject: $oldObject));
	}//end testForwardsUpdatedEventWithBothStates()

	/**
	 * A well-formed deleted event forwards the deleted object.
	 *
	 * @return void
	 */
	public function testForwardsDeletedEvent(): void {
		$object = $this->entity('someapp', 'person');

		$eventService = $this->createMock(EventService::class);
		$eventService->method('hasActiveSubscriptions')->willReturn(true);
		$eventService->expects($this->once())->method('handleObjectDeleted')->with($object);

		$listener = new CloudEventListener($eventService, $this->createMock(LoggerInterface::class), new EventLoopGuard());
		$listener->handle(new ObjectDeletedEvent($object));
	}//end testForwardsDeletedEvent()

	/**
	 * REQ: the catch must be Throwable, not just Exception — this listener
	 * runs synchronously inside an unrelated host save and a TypeError/Error
	 * must never unwind into it.
	 *
	 * @return void
	 */
	public function testContainsThrowableFromEventService(): void {
		$object = $this->entity('someapp', 'person');

		$eventService = $this->createMock(EventService::class);
		$eventService->method('hasActiveSubscriptions')->willReturn(true);
		$eventService->method('handleObjectCreated')->willThrowException(new \TypeError('boom'));

		$logger = $this->createMock(LoggerInterface::class);
		$logger->expects($this->once())->method('error');

		$listener = new CloudEventListener($eventService, $logger, new EventLoopGuard());

		// Must not throw.
		$listener->handle(new ObjectCreatedEvent($object));
		$this->assertTrue(true);
	}//end testContainsThrowableFromEventService()

	/**
	 * Unrelated NC events are ignored before the (relatively expensive)
	 * hasActiveSubscriptions() check even runs.
	 *
	 * @return void
	 */
	public function testIgnoresUnrelatedEvents(): void {
		$eventService = $this->createMock(EventService::class);
		$eventService->expects($this->never())->method('hasActiveSubscriptions');

		$listener = new CloudEventListener($eventService, $this->createMock(LoggerInterface::class), new EventLoopGuard());
		$listener->handle($this->createMock(Event::class));
	}//end testIgnoresUnrelatedEvents()

	/**
	 * A CloudEvent this app wrote is dropped on its marker alone, on a
	 * schema id the guard does not recognise. That is the case after a
	 * register rename, or when the schema is copied into a second register:
	 * the ids stop matching, and only the marker still travels with the row.
	 *
	 * @return void
	 *
	 * @spec openspec/specs/events/spec.md#scenario-provenance-survives-a-register-or-schema-rename
	 */
	public function testAMarkedEventIsSuppressedEvenOnAnUnrecognisedSchemaId(): void {
		$object = $this->entity('someotherapp', '918');
		$object->setObject(
			[
				'type' => 'com.nextcloud.openregister.object.created',
				EventLoopGuard::MARKER_KEY => EventLoopGuard::MARKER_VALUE,
			]
		);

		$eventService = $this->createMock(EventService::class);
		$eventService->method('hasActiveSubscriptions')->willReturn(true);
		$eventService->method('getSelfSchemaIds')->willReturn(['25', '26']);
		$eventService->expects($this->never())->method('handleObjectCreated');

		$listener = new CloudEventListener($eventService, $this->createMock(LoggerInterface::class), new EventLoopGuard());
		$listener->handle(new ObjectCreatedEvent($object));
	}//end testAMarkedEventIsSuppressedEvenOnAnUnrecognisedSchemaId()

	/**
	 * The control beside the test above. An ordinary object on the same
	 * unrecognised schema id, with no marker, is still forwarded. Without
	 * this, the marker test would pass equally against a listener that
	 * suppressed everything it could not place, which is the failure that
	 * makes an instance silently stop emitting events.
	 *
	 * @return void
	 */
	public function testAnUnmarkedObjectOnTheSameSchemaIdIsStillForwarded(): void {
		$object = $this->entity('someotherapp', '918');

		$eventService = $this->createMock(EventService::class);
		$eventService->method('hasActiveSubscriptions')->willReturn(true);
		$eventService->method('getSelfSchemaIds')->willReturn(['25', '26']);
		$eventService->expects($this->once())->method('handleObjectCreated')->with($object);

		$listener = new CloudEventListener($eventService, $this->createMock(LoggerInterface::class), new EventLoopGuard());
		$listener->handle(new ObjectCreatedEvent($object));
	}//end testAnUnmarkedObjectOnTheSameSchemaIdIsStillForwarded()

	/**
	 * The case the ceiling exists for, end to end: the self-schema ids
	 * resolve to nothing, so neither the id guard nor anything else
	 * recognises the machinery's own rows. Forwarding still stops, after a
	 * bounded number of events rather than never.
	 *
	 * Measured before any guard existed, one create produced 255 CloudEvents
	 * and the table reached 45,715 rows, 99.3% of them generated from other
	 * rows.
	 *
	 * @return void
	 */
	public function testWithNoResolvedIdsForwardingStopsAtTheCeiling(): void {
		$eventService = $this->createMock(EventService::class);
		$eventService->method('hasActiveSubscriptions')->willReturn(true);
		$eventService->method('getSelfSchemaIds')->willReturn([]);
		$eventService->expects($this->exactly(EventLoopGuard::MAX_CHAIN))->method('handleObjectCreated');

		$listener = new CloudEventListener($eventService, $this->createMock(LoggerInterface::class), new EventLoopGuard());

		for ($i = 0; $i < (EventLoopGuard::MAX_CHAIN + 10); $i++) {
			$listener->handle(new ObjectCreatedEvent($this->entity('someapp', '19', 'obj-' . $i)));
		}
	}//end testWithNoResolvedIdsForwardingStopsAtTheCeiling()

}//end class
