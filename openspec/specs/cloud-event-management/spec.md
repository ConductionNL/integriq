---
status: implemented
retrofit: true
---

# Cloud Event Management

## Purpose

Integriq provides a Cloud Events section in its SPA where administrators
can browse incoming CloudEvents (CloudEvents spec v1.0), inspect their payload,
and view associated call logs. Cloud Events are stored as `event` objects in
the `openconnector` OpenRegister register. This spec covers the observable
browser UI behaviour and the backend CloudEvents routing internals (covered by
PHPUnit/Newman). It is a retrofit spec.

## Requirements

### Requirement: Cloud Event Management UI (REQ-CE-UI-001)

Integriq MUST provide a Cloud Events section in its SPA where administrators
can browse, inspect, and manage incoming cloud events and their logs.

#### Scenario: cloud events list page mounts and shows content

@e2e tests/e2e/spec-coverage/cloud-event-management.spec.ts
- GIVEN an authenticated admin visits the integriq app
- WHEN they navigate to the Cloud Events section via the sidebar nav or direct URL `/apps/integriq/cloud-events/events`
- THEN the Cloud Events index page renders inside the main content area with content visible

#### Scenario: add cloud event button opens the creation modal

@e2e tests/e2e/spec-coverage/cloud-event-management.spec.ts
- GIVEN the Cloud Events index page is loaded
- WHEN the user clicks the "Add Item" button
- THEN a modal or dialog opens containing the cloud event creation form

#### Scenario: cloud event logs sub-page mounts

@e2e tests/e2e/spec-coverage/cloud-event-management.spec.ts
- GIVEN an authenticated admin
- WHEN they navigate to the Cloud Event logs page at `/apps/integriq/cloud-events/logs`
- THEN the page mounts and renders the main content area

### Requirement: CloudEvents inbound routing (REQ-CE-001)

The system SHALL receive inbound CloudEvents at the configured receiver
endpoint, validate the CloudEvents envelope (specversion, source, type, id),
persist the event as an `event` object in OpenRegister, and route it to any
matching synchronization or rule pipelines based on `type` and `source` filters.

The receiver that implements this requirement is specified in
`openspec/specs/events-cloudevents/spec.md` REQ-017 ("Outside systems SHALL
send CloudEvents to a receiver that checks and routes them"), built by the
archived change `cloudevents-receiver`. Before that change this requirement
was marked implemented while no receiver route existed.


#### Scenario: valid CloudEvents envelope is persisted and routed

- **GIVEN** a valid CloudEvents 1.0 envelope POSTed to the receiver
- **WHEN** the inbound handler processes it
- **THEN** the event is persisted as an `event` object and routed to matching
  pipelines
- @e2e exclude covered by `tests/Unit/Controller/CloudEventReceiverControllerTest.php::testAValidEventIsStoredAndAnswered202` and `tests/Unit/Service/Event/CloudEventReceiverTest.php::testANewEventIsStoredAndRouted` (phpunit); a valid envelope is answered 202, saved as an event object and handed to processEvent for routing

#### Scenario: envelope missing specversion is rejected

- **GIVEN** an envelope missing the required `specversion` field
- **WHEN** the inbound handler validates it
- **THEN** HTTP 400 is returned with a validation error and nothing is persisted
- @e2e exclude covered by `tests/Unit/Controller/CloudEventReceiverControllerTest.php::testAnEnvelopeWithoutASpecversionIsRefusedWith400` (phpunit); 400 'The CloudEvent has no specversion.' and the receiver (which stores) is never called

#### Scenario: matching type invokes the synchronization

- **GIVEN** an event whose `type` matches a configured synchronization trigger
- **WHEN** routing runs
- **THEN** the matching synchronization is run, and the event is recorded on the delivered message (the synchronization reads its own source; the payload is not passed to it)
- @e2e exclude covered by `tests/Unit/Service/EventServiceNextcloudEventTest.php::testOnlyAMatchingEventTypeRunsTheSubscribedSynchronization` (phpunit); an event whose type is in the subscription's `types` runs its synchronization action and is recorded on the delivered message, an event of another type runs nothing
