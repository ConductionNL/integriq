# events Specification

## Purpose
CloudEvent generation and fan-out stay out of their own write path: bookkeeping objects raise no events, fan-out runs after the originating request, subscriptions are resolved once per run, and the rows of the earlier storm can be removed without touching genuine events. Created by archiving change stop-cloudevent-recursion.

## Requirements

### Requirement: CloudEvent generation SHALL NOT react to its own bookkeeping objects
The listener that turns OpenRegister object changes into CloudEvents MUST
ignore objects that are themselves event bookkeeping — the `event`,
`event_message` and `event_subscription` schemas of the `openconnector`
register — and MUST ignore any object carrying the generated-by provenance
marker, regardless of which register holds it.

Without this, creating a CloudEvent object itself raises an object-created
event, which creates another CloudEvent, without bound.

#### Scenario: A generated CloudEvent does not generate another
- **GIVEN** the listener is registered for object-created events
- **WHEN** an object is created in the `openconnector` register under the `event` schema
- **THEN** no further CloudEvent is created
- **AND** no `event_message` rows are created for it
- @e2e exclude covered by `tests/Unit/EventListener/CloudEventListenerTest.php::testSkipsSelfReferenceEventSchema` (phpunit); backend behaviour with no browser surface

#### Scenario: A real object still generates exactly one CloudEvent
- **GIVEN** an application creates an ordinary object in its own register
- **WHEN** the object-created event is dispatched
- **THEN** exactly ONE CloudEvent object is created for it
- @e2e exclude covered by `tests/Unit/EventListener/CloudEventListenerTest.php::testForwardsCreatedEventWhenSubscriptionsExist` (phpunit); backend behaviour with no browser surface

#### Scenario: Provenance survives a register or schema rename
- **GIVEN** a generated CloudEvent that carries the generated-by marker
- **AND** it lives in a register other than `openconnector`
- **WHEN** its creation raises an object-created event
- **THEN** the listener suppresses it on the marker alone
- @e2e exclude covered by `tests/Unit/EventListener/CloudEventListenerTest.php::testAMarkedEventIsSuppressedEvenOnAnUnrecognisedSchemaId` (phpunit); backend behaviour with no browser surface

### Requirement: Event fan-out SHALL NOT run inside the originating write request
Subscription matching, `event_message` creation and delivery MUST happen in a
background job. The web request that created the object MUST NOT pay for them,
and an unreachable push subscriber MUST NOT be able to stall an unrelated
application's write.

#### Scenario: Object create returns without fanning out
- **WHEN** an object is created through the API
- **THEN** the response completes without creating `event_message` rows
- **AND** exactly one processing job is enqueued
- @e2e exclude covered by `tests/Unit/Service/EventServiceFanOutOffRequestTest.php::testAnObjectWriteQueuesOneJobAndCreatesNoMessages` (phpunit); backend behaviour with no browser surface

#### Scenario: An unreachable subscriber does not block the writer
- **GIVEN** an active push subscription whose endpoint never responds
- **WHEN** an object is created
- **THEN** the create still returns promptly
- **AND** the delivery failure is recorded against the message, not the writer
- @e2e exclude covered by `tests/Unit/Service/EventServiceFanOutOffRequestTest.php::testAnUnreachableSubscriberDoesNotBlockTheWriter` (phpunit); the object write saves its event and queues one job without calling the push sink; the queued run's 30-second timeout is caught and saved on the event_message as failed with the curl error, nothing is thrown

### Requirement: Active subscriptions SHALL be resolved once per processing run
Matching MUST NOT re-query the subscription set for every event.

#### Scenario: Batch of events queries subscriptions once
- **WHEN** a processing run handles multiple queued events
- **THEN** the active subscription set is fetched once and reused
- @e2e exclude covered by `tests/Unit/Service/EventServiceFanOutOffRequestTest.php::testAQueuedRunQueriesTheSubscriptionsOnce` (phpunit); backend behaviour with no browser surface

### Requirement: The storm's rows SHALL be removable without touching genuine events
An administrator MUST be able to delete the CloudEvents generated from other
CloudEvents (source `/objects/com.nextcloud.openregister.object.created`,
`.updated` or `.deleted`) and the `event_message` rows whose event is gone,
through a command that reports before it deletes and counts what was removed.

#### Scenario: A dry run deletes nothing
- **WHEN** `occ integriq:events:purge-recursion` runs without `--apply`
- **THEN** it reports the number of events, how many were generated from events, and the orphaned messages
- **AND** nothing is deleted
- @e2e exclude occ command with no UI surface, covered by PHPUnit PurgeEventRecursionTest

#### Scenario: Apply removes the storm and keeps genuine events
- **WHEN** it runs with `--apply`
- **THEN** exactly the generated events and the orphaned messages are deleted
- **AND** a genuine event, and a message that names no event, remain
- @e2e exclude occ command with no UI surface, covered by PHPUnit PurgeEventRecursionTest

#### Scenario: A shortfall is not reported as a cleanup
- **WHEN** OpenRegister removes fewer rows than planned
- **THEN** the command exits 1 and says the cleanup did not finish
- @e2e exclude occ command with no UI surface, covered by PHPUnit PurgeEventRecursionTest
