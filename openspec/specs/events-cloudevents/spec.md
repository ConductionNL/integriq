# events-cloudevents Specification

## Purpose
TBD - created by archiving change retrofit-2026-05-24-events-cloudevents. Update Purpose after archive.


## Requirements

### Requirement: CloudEvent fan-out to matching subscriptions (REQ-001)

`EventService::processEvent(ObjectEntity $event)` MUST query OR for every
`event_subscription` with `status = 'active'`, evaluate each against the event via
`doesEventMatchSubscription`, and persist a new `event_message` for each match.
A subscription matches when (a) its `types[]` is empty OR includes
`event.type`, AND (b) its `source` is null OR matches `event.source` exactly,
AND (c) every entry in its `filters[]` array evaluates to true via `evaluateFilters`.
`evaluateFilters` MUST support five filter dialects: `exact` (field equality), `prefix`
(`str_starts_with`), `suffix` (`str_ends_with`), `expression` (Symfony ExpressionLanguage evaluated
against the event data as context), and `jsonlogic` (the `jwadhams/json-logic-php` library's
`JsonLogic::apply($filter['jsonlogic'], $eventData)`, coerced to boolean — the same library already used
by `EndpointService`'s rule-condition engine, applied here for the first time to event-subscription
filters). When ANY filter in the array fails, the subscription is rejected; only an
all-pass result delivers the message. For each created message, the method MUST resolve the subscription's
effective delivery action (`action.kind`, defaulting to `webhook` when `action` is absent — see REQ-008)
and, when the matched subscription has `style = 'push'`, dispatch accordingly: `kind='webhook'` invokes
`deliverMessage` unchanged; `kind='synchronization'`/`kind='job'` invoke the corresponding REQ-008 handler
instead of `deliverMessage`. The method MUST log + rethrow on any exception, and MUST return the array of
created `event_message` ObjectEntities.

#### Scenario: an event with no matching subscriptions produces zero messages
@e2e exclude covered by `tests/Unit/Service/EventServiceTest.php::testProcessEventReturnsEmptyArrayWhenNoSubscriptions` (phpunit); a background fan-out rule (processEvent persists no event_message when no subscription matches) with no screen of its own

- **GIVEN** an event with `type = 'com.example.foo'` and no active subscriptions
  whose `types` array contains that type
- **WHEN** `processEvent($event)` runs
- **THEN** the method SHALL return `[]`
- **AND** no `event_message` SHALL be persisted

#### Scenario: a matching push subscription with no configured action triggers immediate webhook delivery
@e2e exclude covered by `tests/Unit/Service/EventServiceNextcloudEventTest.php::testDefaultActionDispatchesWebhook` (phpunit); an outbound delivery (processEvent persists a pending message and POSTs it to the webhook sink) with no screen of its own

- **GIVEN** an event matching subscription `S` (style=push, sink=https://x/cb, `action` absent)
- **WHEN** `processEvent($event)` runs
- **THEN** an `event_message` SHALL be persisted with `status='pending'`
- **AND** `deliverMessage` SHALL be invoked on that message (default `action.kind = 'webhook'`)
- **AND** the message persists `status='delivered'` on 2xx response

#### Scenario: filter array short-circuits on first fail
@e2e exclude a pure filter rule (evaluateFilters stops at the first failing filter) with no screen of its own; asserted by PHPUnit

- **GIVEN** a subscription with `filters = [{exact: {a: 1}}, {prefix: {b: 'pre-'}}]`
  and an event with `a = 2`
- **WHEN** `evaluateFilters($eventData, $filters)` runs
- **THEN** the method SHALL return `false` after evaluating only the `exact` filter
- **AND** the `prefix` filter SHALL NOT be evaluated

#### Scenario: a subscription with empty types[] matches every event type
@e2e exclude a pure matching rule (empty types[] matches every event type in doesEventMatchSubscription) with no screen of its own; asserted by PHPUnit

- **GIVEN** a subscription with `types = []`
- **WHEN** `doesEventMatchSubscription` runs against any event
- **THEN** the `types` gate SHALL be a no-op (no rejection on type mismatch)

#### Scenario: a jsonlogic filter evaluates against the event payload
@e2e exclude a pure filter rule (a jsonlogic filter evaluated by JsonLogic::apply against the event payload) with no screen of its own; asserted by PHPUnit

- **GIVEN** a subscription with `filters = [{jsonlogic: {"in": ["invoice", {"var":
  "data.attributes.tags"}]}}]` and an event whose `data.attributes.tags` includes `"invoice"`
- **WHEN** `evaluateFilters($eventData, $filters)` runs
- **THEN** the method SHALL return `true` for that filter entry via `JsonLogic::apply`

#### Notes

- ExpressionLanguage filters evaluate caller-supplied expression strings against the
  event payload. Subscription owners (whoever can call `subscribe`) effectively get
  code-execution-equivalent over an event data context. Observed-but-suspicious;
  flagged for security review. (The main spec's REQ-005 Notes also flag missing auth on `subscribe`; at
  HEAD that is stale at the ACTION level — `subscribe` now enforces the ADR-023 `event.subscribe` action
  via `ActionAuthService::requireAction` — but the per-OBJECT ownership gap noted there remains open.)
  `jsonlogic` does NOT carry this risk — its operator set has no code-execution primitive —
  but still evaluates subscriber-supplied logic against the full event payload; see
  `nextcloud-event-hub` `design.md` Security Considerations.

### Requirement: Push delivery with status tracking and retry sweep (REQ-002)

`EventService::deliverMessage(ObjectEntity $message)` MUST resolve the message's
`subscriptionId` to an `event_subscription` via OR `find`, return `false` early if
either the message's subscription ID is null OR the subscription does not exist OR
the subscription's `style !== 'push'`. For push subscriptions the method MUST POST
the message payload (JSON-encoded) to `subscription.sink` with `Content-Type:
application/cloudevents+json`, a 30-second timeout, and any extra headers from
`subscription.protocolSettings.headers`.

**Success path.** On a 2xx response the method MUST persist the message with
`status='delivered'`, `deliveredAt` (ISO 8601), `nextAttempt=null`, and a
`deliveryResponse` block containing `statusCode` + `body`, and return `true`.

**Failure path.** On any non-2xx response OR any thrown exception, the method
MUST log the error and persist, in one save:

- `retryCount` incremented by 1;
- `lastAttempt` = ISO 8601 now;
- an entry appended to `attempts[]` with `{at, statusCode|null, error|null}`;
- when the incremented `retryCount < maxRetries`:
  `status='failed'` and `nextAttempt = lastAttempt + min(baseSeconds × factor^(retryCount−1),
  capSeconds)`; when the failing response carries a `Retry-After` header (seconds or
  HTTP-date), `nextAttempt` MUST be the LATER of the backoff value and the
  header value (the header may delay a retry, never hasten it);
- when the incremented `retryCount >= maxRetries`: `status='abandoned'` and
  `nextAttempt=null` (terminal — see the schema's own lifecycle contract);

and return `false`. `baseSeconds`, `factor`, `capSeconds`, and `maxRetries` default to the existing class
constants (`RETRY_BASE_SECONDS=60`, `RETRY_FACTOR=4`, `RETRY_CAP_SECONDS=21600`, `maxRetries` default `5`)
UNLESS the resolved subscription declares `retryPolicy` (see REQ-009), in which case each present key in
`retryPolicy` overrides the corresponding default independently — a `retryPolicy` setting only
`maxRetries` still uses the default `baseSeconds`/`factor`/`capSeconds`. This same failure-path bookkeeping
(retryCount/lastAttempt/attempts[]/status/nextAttempt) applies verbatim when the delivery attempt is a
`synchronization` or `job` action dispatch (REQ-008), not only an HTTP POST — "delivery" in this
requirement means "the configured action attempt," of which an HTTP POST is the default kind.

**Sweep.** `processRetries(int $maxRetries=5)` MUST select every `event_message`
with `status IN ('pending','failed')` AND `retryCount < $maxRetries` AND
(`nextAttempt` null OR `nextAttempt <= now`), attempt delivery for each via
`deliverMessage` (or the REQ-008 action handler for non-webhook messages), and return the count of
successful deliveries. The sweep's `$maxRetries` parameter is a sweep-level pre-filter only (a coarse,
global safety cap); it MUST NOT be treated as authoritative over a message's own subscription-declared
`retryPolicy.maxRetries` — the terminal `abandoned` decision is made per-message by the failure-path logic
above using the resolved subscription's own `maxRetries`, so a message whose subscription sets
`maxRetries=3` correctly reaches `abandoned` (and stops being swept, because its `status` is no longer
`pending`/`failed`) even when the sweep itself is invoked with the default `$maxRetries=5`. The sweep MUST
NOT select messages whose `status` is `delivered` or `abandoned`, and MUST NOT re-attempt a message before
its `nextAttempt`.

#### Scenario: 2xx delivery marks the message delivered
@e2e exclude covered by `tests/Unit/Service/EventServiceTest.php::testDeliverMessageSuccessMarksDelivered` (phpunit); an outbound delivery (a 2xx from the sink marks the message delivered) needing an external webhook receiver

- **GIVEN** a `pending` push message
- **WHEN** `deliverMessage(...)` runs AND the sink returns HTTP 200
- **THEN** the message SHALL be persisted with `status='delivered'`, a `deliveredAt`
  ISO timestamp, `nextAttempt=null`, and `deliveryResponse.statusCode = 200`
- **AND** the method SHALL return `true`

#### Scenario: a failed delivery increments retryCount and schedules a backoff retry
@e2e exclude covered by `tests/Unit/Service/EventServiceTest.php::testDeliverMessageFailureSchedulesBackoff` (phpunit); an outbound delivery (a 500 from the sink increments retryCount and schedules a 60s backoff) needing an external webhook receiver

- **GIVEN** a `pending` push message with `retryCount = 0`, no `retryPolicy` set on its subscription, AND a
  sink returning HTTP 500
- **WHEN** `deliverMessage(...)` runs
- **THEN** the message SHALL be persisted with `status='failed'`,
  `retryCount = 1`, `lastAttempt` set, and `nextAttempt ≈ lastAttempt + 60s`
- **AND** `attempts[]` SHALL contain one entry with `statusCode = 500`
- **AND** the method SHALL return `false`

#### Scenario: Retry-After delays the next attempt beyond the backoff
@e2e exclude covered by `tests/Unit/Service/EventServiceTest.php::testDeliverMessageRetryAfterWins` and `::testRetryAfterIsReadAsSecondsOrAnHttpDate` (phpunit); an outbound delivery (a Retry-After header delays nextAttempt beyond the backoff) needing an external webhook receiver

- **GIVEN** a push message with `retryCount = 0` AND a sink returning HTTP 429
  with `Retry-After: 600`
- **WHEN** `deliverMessage(...)` runs
- **THEN** `nextAttempt` SHALL be ~600s after `lastAttempt` (the header value,
  because it exceeds the 60s backoff step)

#### Scenario: the final failed attempt transitions the message to terminal abandoned
@e2e exclude covered by `tests/Unit/Service/EventServiceTest.php::testDeliverMessageFinalAttemptAbandons` (phpunit); an outbound delivery (the final failed attempt makes the message abandoned) needing an external webhook receiver

- **GIVEN** a push message with `retryCount = 4` and `$maxRetries = 5` AND a
  failing sink
- **WHEN** `deliverMessage(...)` runs
- **THEN** the message SHALL be persisted with `status='abandoned'`,
  `retryCount = 5`, and `nextAttempt = null`
- **AND** subsequent `processRetries` sweeps SHALL never select it again

#### Scenario: the sweep retries failed messages whose nextAttempt has passed
@e2e exclude covered by `tests/Unit/Service/EventServiceTest.php::testProcessRetriesSelectionMatrix` (phpunit); a background job rule (processRetries only retries messages whose nextAttempt has passed) with no screen of its own

- **GIVEN** a `failed` message with `retryCount = 2` and `nextAttempt` in the
  past, AND a `failed` message with `nextAttempt` one hour in the future
- **WHEN** `processRetries(5)` runs
- **THEN** `deliverMessage` SHALL be invoked for the first message only

#### Scenario: processRetries respects the maxRetries cap
@e2e exclude covered by `tests/Unit/Service/EventServiceTest.php::testProcessRetriesSelectionMatrix` (phpunit); a background job rule (processRetries skips messages at the maxRetries cap) with no screen of its own

- **GIVEN** a `failed` message with `retryCount = 5` and `processRetries($maxRetries=5)`
- **WHEN** the sweep runs
- **THEN** `deliverMessage` SHALL NOT be invoked for that message

#### Scenario: delivered and abandoned messages are never swept
@e2e exclude covered by `tests/Unit/Service/EventServiceTest.php::testProcessRetriesSelectionMatrix` (phpunit); a background job rule (processRetries never sweeps delivered or abandoned messages) with no screen of its own

- **GIVEN** one `delivered` message and one `abandoned` message
- **WHEN** `processRetries(5)` runs
- **THEN** `deliverMessage` SHALL NOT be invoked for either message

#### Scenario: a subscription-declared retryPolicy overrides the default backoff schedule
@e2e exclude covered by `tests/Unit/Service/EventServiceNextcloudEventTest.php::testCustomRetryPolicyOverridesBackoffAndAbandonThreshold` (phpunit); a timing rule (a subscription retryPolicy overrides the backoff and abandon threshold) not observable in a page

- **GIVEN** a subscription with `retryPolicy = {baseSeconds: 30, factor: 2, capSeconds: 1800,
  maxRetries: 3}` and a message at `retryCount = 0` whose delivery fails
- **WHEN** `deliverMessage(...)` runs
- **THEN** `nextAttempt` SHALL be `lastAttempt + 30s` (not the default 60s)
- **AND** the message SHALL reach `status='abandoned'` after its 3rd failed attempt (not the default 5th)

#### Scenario: a partial retryPolicy only overrides the keys it sets
@e2e exclude covered by `tests/Unit/Service/EventServiceNextcloudEventTest.php::testPartialRetryPolicyOnlyOverridesSetKeys` (phpunit); a timing rule (a partial retryPolicy overrides only maxRetries and keeps the default backoff) not observable in a page

- **GIVEN** a subscription with `retryPolicy = {maxRetries: 8}` only
- **WHEN** a delivery fails at `retryCount = 0`
- **THEN** `nextAttempt` SHALL still use the default `baseSeconds=60`/`factor=4` schedule
- **AND** the message SHALL only reach `abandoned` after 8 failed attempts, not the default 5

#### Notes

- The old `id > $cursor` filter matched no row (a property filter on a property
  no message declares) and a v4 uuid orders nothing; REQ-003 now pages on
  `created` with an opaque cursor (#1276).

### Requirement: Pull subscription cursor pagination (REQ-003)

Pull-based subscriptions MUST be served via cursor pagination.
`EventService::pullEvents(ObjectEntity $subscription, ?int $limit=100, ?string
$cursor=null)` MUST query `event_message` filtered by the subscription's UUID and
`status='pending'`, sorted by `created` ascending (oldest first). The cursor MUST
be opaque: it holds the `created` time of the last message returned and the ids
returned at that same second (#1276). When `$cursor` is non-null, the method MUST
read from that `created` time on (`gte`) and skip the ids the cursor lists, so a
page neither repeats nor skips a message, also when several share a second. A
cursor the method did not write MUST read from the start. The method MUST return
an array `{messages: ObjectEntity[], cursor: string|null}` (`null` when the result
is empty), so the caller can pass it on the next `pull` call to continue pagination.
`EventsController::pull(string $subscriptionId)` MUST resolve the subscription via OR
`find`, return 404 if missing, return 400 if `style !== 'pull'`, and otherwise call
`EventService::pullEvents` passing `limit` and `cursor` query parameters from the
request.

#### Scenario: a pull call without a cursor returns the first page
@e2e exclude covered by `tests/Unit/Service/EventServiceTest.php::testPullEventsReadsOldestFirstAndAnEmptyPageHasNoCursor` and `::testPullEventsPagesOnCreatedWithoutRepeatsOrSkips` (phpunit); an HTTP contract (cursor pagination on GET pull of a pull subscription) with no screen of its own

- **GIVEN** a pull subscription with 150 pending messages and `pull(subscriptionId)`
  with `limit=100`
- **WHEN** the controller runs
- **THEN** the response SHALL contain 100 messages
- **AND** `cursor` SHALL be an opaque string naming the 100th message's position
- **AND** subsequent `pull` calls with that cursor SHALL return the remaining 50

#### Scenario: a pull call on a push-style subscription returns 400
@e2e exclude an HTTP contract (400 on pull of a push-style subscription) with no screen of its own; asserted by PHPUnit

- **GIVEN** a subscription with `style='push'`
- **WHEN** `EventsController::pull($subscriptionId)` runs
- **THEN** the response SHALL be HTTP 400 with `error = "Subscription is not pull-based"`

#### Scenario: an empty result returns a null cursor
@e2e exclude covered by `tests/Unit/Service/EventServiceTest.php::testPullEventsReadsOldestFirstAndAnEmptyPageHasNoCursor` (phpunit); an HTTP contract (pullEvents returns a null cursor on an empty result) with no screen of its own

- **GIVEN** a pull subscription with zero pending messages
- **WHEN** `pullEvents(...)` runs
- **THEN** the result SHALL be `{messages: [], cursor: null}`

#### Notes

- The old `id > $cursor` filter matched no row (a property filter on a property
  no message declares) and a v4 uuid orders nothing; REQ-003 now pages on
  `created` with an opaque cursor (#1276).

### Requirement: OR object lifecycle → CloudEvent producer (REQ-004)

OR object lifecycle changes MUST be turned into canonical CloudEvents.
`EventService::handleObjectCreated(ObjectEntity $object)`,
`handleObjectUpdated(ObjectEntity $oldObject, ObjectEntity $newObject)`, and
`handleObjectDeleted(ObjectEntity $object)` MUST each persist a new `event` record
in OR with the canonical CloudEvents shape: `source = '/objects/<type>'`, `type` =
the corresponding `com.nextcloud.openregister.object.{created,updated,deleted}`,
`time` = ISO 8601 now, `subject` = the object UUID, `data.type` + `data.id` = the
object's type + UUID, AND (for created/updated) `data.attributes` = the object's
serialised state. For updated events the `data.previous.attributes` MUST carry the
old state. After persisting the `event`, each handler MUST invoke `processEvent`
and return its result.

#### Scenario: created handler emits a CloudEvent with full attributes
@e2e exclude a background event (handleObjectCreated persists a created CloudEvent with full attributes) with no screen of its own; asserted by PHPUnit

- **GIVEN** a newly-created `ObjectEntity` of type `person` with UUID `uuid-1`
- **WHEN** `handleObjectCreated($object)` runs
- **THEN** a new `event` record SHALL be persisted with
  `type='com.nextcloud.openregister.object.created'`, `source='/objects/person'`,
  `subject='uuid-1'`, AND `data.attributes` equal to the object's serialised state
- **AND** `processEvent` SHALL be invoked

#### Scenario: updated handler carries previous state under data.previous
@e2e exclude a background event (handleObjectUpdated carries the old state under data.previous) with no screen of its own; asserted by PHPUnit

- **GIVEN** an `oldObject` (state A) AND a `newObject` (state B)
- **WHEN** `handleObjectUpdated($oldObject, $newObject)` runs
- **THEN** the persisted `event.data.previous.attributes` SHALL equal state A
- **AND** the persisted `event.data.attributes` SHALL equal state B

#### Scenario: deleted handler omits attributes (object is gone)
@e2e exclude a background event (handleObjectDeleted omits data.attributes) with no screen of its own; asserted by PHPUnit

- **GIVEN** a deleted `ObjectEntity` of type `person` with UUID `uuid-1`
- **WHEN** `handleObjectDeleted($object)` runs
- **THEN** the persisted `event.data` SHALL contain `type` and `id` only — no
  `attributes` block

#### Notes

- All three handlers compute `userId` as `objectData['userId'] ?? null` — the
  userId reflects the object's owner field, not the actor who triggered the change.
  For audit-trail purposes the correct field would be the Nextcloud session user.
  Observed; flagged.

### Requirement: Events and subscriptions REST surface (REQ-005)

`EventsController` MUST expose seven JSON endpoints, each marked
`@NoAdminRequired` and `@NoCSRFRequired`:

- `messages(int $id)` — returns the event AND its messages (404 if event missing)
- `subscribe()` — creates a new `event_subscription` from request params, stripping
  any `_*`-prefixed internal fields; returns 400 on any exception
- `updateSubscription(string $subscriptionId)` — updates an existing subscription
  the same way; returns 404 if missing, 400 on other exceptions
- `unsubscribe(string $subscriptionId)` — deletes the subscription; returns 404
  if missing
- `subscriptions()` — lists subscriptions filtered by any request param (with `_*`
  internal fields stripped); returns `{results: [...]}`
- `subscriptionMessages(string $subscriptionId)` — returns the subscription + its
  messages (404 if missing)
- `pull(string $subscriptionId)` — see REQ-003 (cursor pagination on pull
  subscriptions)

Every list method MUST honour optional `limit` (default 50) and `offset` (default 0)
query parameters.

#### Scenario: subscribing with a valid payload returns the saved subscription
@e2e exclude an HTTP contract (POST /api/events/subscriptions returns the saved subscription) with no screen of its own; asserted by PHPUnit

- **GIVEN** a request `POST /api/events/subscriptions` with body
  `{types: ['com.x'], style: 'push', sink: 'https://x/cb'}`
- **WHEN** `subscribe()` runs
- **THEN** an `event_subscription` SHALL be persisted in OR
- **AND** the response SHALL be HTTP 200 with the saved object's serialised state

#### Scenario: updating a missing subscription returns 404
@e2e exclude an HTTP contract (404 on updateSubscription of a missing subscription) with no screen of its own; asserted by PHPUnit

- **GIVEN** `updateSubscription('missing-uuid')`
- **WHEN** the controller runs
- **THEN** the response SHALL be HTTP 404 with
  `error = "Subscription not found"`

#### Notes

- **Security / IDOR**: every controller method is `@NoAdminRequired` with no
  per-object authorization check — any authenticated Nextcloud user can list, modify,
  or delete ANY subscription by UUID, regardless of who owns it. Compare with
  hydra-gate-no-admin-idor pattern. **Severity: high — flagged for security review.**
- **CSRF**: `@NoCSRFRequired` removes Nextcloud's built-in CSRF token requirement on
  state-changing endpoints (`subscribe`, `updateSubscription`, `unsubscribe`). The
  intent is presumably to allow API consumers without a Nextcloud session, but the
  effect is that any authed browser tab can trigger these endpoints on a victim's
  session. Observed; flagged.
- The internal-field strip (`str_starts_with($key, '_')`) is a shallow guard that
  does not stop the caller from supplying arbitrary other top-level fields on a
  schema-less save. Observed; flagged.

### Requirement: Delivery attempt audit trail on the message (REQ-006)

The `event_message` schema SHALL declare an `attempts` array property; each
delivery attempt (immediate push or sweep-driven) SHALL append exactly one entry
`{at: ISO 8601, statusCode: int|null, error: string|null}` — `statusCode` for
HTTP-level failures, `error` for transport exceptions, both null only on
success. The array is naturally bounded by `maxRetries + 1` entries. The
existing `deliveryResponse`/`error` fields continue to reflect only the most
recent outcome.

#### Scenario: each failed attempt appends one audit entry
@e2e exclude an outbound delivery (each attempt appends one attempts[] entry across 503, timeout and 200) needing an external webhook receiver; asserted by PHPUnit

- **GIVEN** a message that fails twice (HTTP 503, then a connection timeout) and
  then succeeds
- **WHEN** the three attempts have run
- **THEN** `attempts[]` SHALL contain exactly three entries in order: one with
  `statusCode = 503`, one with a non-null `error`, one with `statusCode = 200`
  and `error = null`

### Requirement: Scheduled retry sweep background job (REQ-007)

The retry sweep MUST run from cron without any manual call site. A NC
background job `lib/BackgroundJob/EventRetryJob.php` (TimedJob, interval 300
seconds) SHALL invoke `EventService::processRetries()`. The job MUST be
registered via `<background-jobs>` in `appinfo/info.xml` (NOT via a
non-existent `IRegistrationContext::registerJob()` call). The job MUST catch
and log any exception from the sweep so a single poisoned message cannot wedge
the cron pipeline.

#### Scenario: the retry job is registered and runs the sweep
@e2e exclude a background job (EventRetryJob runs processRetries from cron) with no screen of its own; asserted by PHPUnit; covered in part by `tests/Unit/BackgroundJob/EventRetryJobTest.php::testRunInvokesProcessRetries` (phpunit; the run is asserted, the cron registration and the delivered transition are not)

- **GIVEN** the app is installed and cron runs
- **WHEN** the `EventRetryJob` interval elapses
- **THEN** `processRetries()` SHALL be invoked
- **AND** a due `failed` message with a reachable sink SHALL transition to
  `delivered` without any manual intervention

#### Scenario: a sweep exception is contained
@e2e exclude a background job (EventRetryJob logs a sweep exception without rethrowing) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/BackgroundJob/EventRetryJobTest.php::testRunContainsExceptions` (phpunit)

- **GIVEN** `processRetries()` throws for one corrupt message
- **WHEN** `EventRetryJob` runs
- **THEN** the job SHALL log the exception and complete without rethrowing

### Requirement: CloudEventListener registration and safety guards (REQ-008)

`CloudEventListener` MUST be registered on OpenRegister's `ObjectCreatedEvent`,
`ObjectUpdatedEvent`, and `ObjectDeletedEvent` in `Application.php`, forwarding
into `EventService::handleObjectCreated`/`handleObjectUpdated`/
`handleObjectDeleted` (REQ-004) subject to two guards evaluated in this order:

1. **Firehose gate**: `EventService::hasActiveSubscriptions()` MUST be
   checked first. When it returns `false` (no `event_subscription` with
   `status = 'active'` exists anywhere on the instance), the listener MUST
   return without calling any `EventService` method and without any OR
   write.
2. **Self-reference guard**: when at least one active subscription exists,
   the listener MUST inspect the affected object's `register`/`schema`
   (`getObject()` for created/deleted, `getNewObject()` for updated) and
   return without forwarding when `register === 'openconnector'` AND
   `schema` is `event` or `event_message` — CloudEvent-machinery's own
   storage, whose mutation would otherwise re-trigger this listener.

Additionally, for `ObjectUpdatedEvent`, when `getOldObject()` returns `null`
the listener MUST log a warning and return without calling
`handleObjectUpdated` (rather than passing `null` into its non-nullable
parameter). The listener's top-level exception handling MUST catch
`\Throwable`, not only `\Exception`, so a `TypeError`/`Error` cannot unwind
into the host app's save operation that triggered the underlying OR event.

#### Scenario: a matching event with an active subscription is forwarded
@e2e exclude a background listener (CloudEventListener forwards a matching object event to EventService) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/EventListener/CloudEventListenerTest.php::testForwardsCreatedEventWhenSubscriptionsExist` (phpunit)

- **GIVEN** at least one active `event_subscription` exists
- **AND** an OR object of register `someapp`/schema `person` is created
- **WHEN** `ObjectCreatedEvent` fires
- **THEN** `CloudEventListener` MUST call
  `EventService::handleObjectCreated($object)`

#### Scenario: zero active subscriptions means zero forwarding, for every event type
@e2e exclude a background listener (no active subscription means CloudEventListener forwards nothing) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/EventListener/CloudEventListenerTest.php::testSkipsAllForwardingWhenNoActiveSubscriptions` (phpunit)

- **GIVEN** no `event_subscription` with `status = 'active'` exists anywhere
  on the instance
- **WHEN** any `ObjectCreatedEvent`, `ObjectUpdatedEvent`, or
  `ObjectDeletedEvent` fires, for any register/schema
- **THEN** `CloudEventListener` MUST NOT call `handleObjectCreated`,
  `handleObjectUpdated`, or `handleObjectDeleted`
- **AND** no `event` OR object MUST be persisted

#### Scenario: the CloudEvent machinery's own writes are never re-forwarded
@e2e exclude covered by `tests/Unit/EventListener/CloudEventListenerGoldenTest.php::testSelfReferencesAreSkippedOnEveryKind` (phpunit); a background listener (CloudEventListener never re-forwards its own event/event_message writes) with no screen of its own

- **GIVEN** at least one active `event_subscription` exists
- **AND** an OR object of register `openconnector`/schema `event` (or
  `event_message`) is created or updated
- **WHEN** the corresponding `ObjectCreatedEvent`/`ObjectUpdatedEvent` fires
- **THEN** `CloudEventListener` MUST NOT forward it to `EventService`
- **AND** no further `event`/`event_message` object MUST be persisted as a
  result (breaking the recursion described in `design.md`)

#### Scenario: an ordinary openconnector-register object still forwards
@e2e exclude a background listener (an openconnector source object still forwards past the self-reference guard) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/EventListener/CloudEventListenerTest.php::testForwardsOpenconnectorObjectsThatAreNotSelfReferences` (phpunit)

- **GIVEN** at least one active `event_subscription` exists
- **AND** an OR object of register `openconnector`/schema `source` (NOT
  `event`/`event_message`) is created
- **WHEN** `ObjectCreatedEvent` fires
- **THEN** `CloudEventListener` MUST forward it normally (the self-reference
  guard is schema-specific, not register-wide)

#### Scenario: a null previous-object-state update is skipped, not crashed
@e2e exclude covered by `tests/Unit/EventListener/CloudEventListenerGoldenTest.php::testMissingOldStateWarnsOnlyForForwardableObjects` (phpunit); a background listener (a null old object on update is logged and skipped) with no screen of its own

- **GIVEN** at least one active `event_subscription` exists
- **AND** an `ObjectUpdatedEvent` fires whose `getOldObject()` returns `null`
- **WHEN** `CloudEventListener::handle()` runs
- **THEN** it MUST log a warning and return without calling
  `handleObjectUpdated`
- **AND** it MUST NOT throw

#### Scenario: a Throwable from EventService does not unwind into the host save
@e2e exclude a background listener (a Throwable from EventService is caught and not propagated to the host save) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/EventListener/CloudEventListenerTest.php::testContainsThrowableFromEventService` (phpunit)

- **GIVEN** `EventService::handleObjectCreated()` throws a `\TypeError` (not
  an `\Exception`)
- **WHEN** `CloudEventListener::handle()` processes the corresponding event
- **THEN** the `\TypeError` MUST be caught and logged
- **AND** `handle()` MUST NOT propagate it to its caller

### Requirement: A subscription's action dispatch MUST support webhook, synchronization, or job kinds (REQ-008)

`EventService` MUST resolve, for each created `event_message` (REQ-001), the matched subscription's
effective delivery action from an optional `event_subscription.action` field declaring `{kind:
'webhook'|'synchronization'|'job', sink?, synchronizationId?, jobId?}`. When `action` is absent, the
effective `kind` MUST be `webhook` using the subscription's existing top-level `sink` field — 100% unchanged
behaviour for every subscription created before this requirement existed. Dispatch MUST proceed as follows:

- `kind='webhook'`: `deliverMessage` runs exactly as specified in REQ-002.
- `kind='synchronization'`: resolve `action.synchronizationId` to a `synchronization` OR object. If
  unresolvable, persist the message `status='failed'` with `error='synchronization not found'` and apply
  REQ-002's failure-path bookkeeping (this is a retryable condition — the referenced synchronization may be
  created later or the reference corrected). If resolved, invoke `SynchronizationService::synchronize($synchronization)`;
  any thrown exception, OR a synchronization result that reports failure, is treated as a REQ-002 failure-path
  attempt; a successful run is treated as a REQ-002 success-path attempt (`status='delivered'`).
- `kind='job'`: resolve `action.jobId` to a `job` OR object with the same not-found handling as above, then
  invoke `JobService::executeJob($job, forceRun: true)` with the same success/failure bookkeeping.

`kind='synchronization'`/`kind='job'` MUST NOT invoke `deliverMessage` (no HTTP request is made for these
kinds) and MUST NOT apply `webhook-signing` (there is no outbound HTTP request to sign). An unrecognised
`action.kind` value MUST be treated as a configuration error: the `event_message` is persisted
`status='failed'` with a descriptive `error`, WITHOUT incrementing `retryCount` toward eventual retry (a
config error will not self-resolve on retry) — surfaced to operators via the dead-letter detail view
(`dead-letter-replay` REQ-DLR-002).

#### Scenario: action.kind=synchronization runs the synchronization instead of an HTTP call
@e2e exclude covered by `tests/Unit/Service/EventServiceNextcloudEventTest.php::testActionKindSynchronizationRunsSynchronization` (phpunit); a background dispatch (action.kind=synchronization runs SynchronizationService instead of an HTTP call) with no screen of its own

- **GIVEN** a subscription with `action = {kind: 'synchronization', synchronizationId: '<uuid>'}` matching
  an incoming event
- **WHEN** `processEvent` dispatches the created `event_message`
- **THEN** `SynchronizationService::synchronize` SHALL be invoked with the resolved synchronization
- **AND** `deliverMessage` SHALL NOT be invoked
- **AND** on a successful run the message SHALL be persisted `status='delivered'`

#### Scenario: action.kind=synchronization failure follows the standard retry/backoff/abandon machine
@e2e exclude covered by `tests/Unit/Service/EventServiceNextcloudEventTest.php::testActionKindSynchronizationFailureEntersRetryMachine` (phpunit); a background dispatch (a failing synchronization action follows the retry/backoff/abandon machine) with no screen of its own

- **GIVEN** the same subscription AND `SynchronizationService::synchronize` throws
- **WHEN** the dispatch runs
- **THEN** the message SHALL be persisted `status='failed'`, `retryCount` incremented, and `nextAttempt`
  scheduled per REQ-002's backoff (or the subscription's `retryPolicy`)
- **AND** repeated failures SHALL eventually reach `status='abandoned'` exactly as a webhook would

#### Scenario: action.kind=job runs the job instead of an HTTP call
@e2e exclude covered by `tests/Unit/Service/EventServiceNextcloudEventTest.php::testActionKindJobRunsJob` (phpunit); a background dispatch (action.kind=job runs JobService::executeJob instead of an HTTP call) with no screen of its own

- **GIVEN** a subscription with `action = {kind: 'job', jobId: '<uuid>'}` matching an incoming event
- **WHEN** `processEvent` dispatches the created `event_message`
- **THEN** `JobService::executeJob` SHALL be invoked (`forceRun: true`) with the resolved job
- **AND** `deliverMessage` SHALL NOT be invoked

#### Scenario: an unrecognised action.kind fails once without entering the retry loop
@e2e exclude covered by `tests/Unit/Service/EventServiceNextcloudEventTest.php::testUnrecognisedActionKindFailsOnceWithoutRetryIncrement` (phpunit); a background dispatch (an unrecognised action.kind fails once without incrementing retryCount) with no screen of its own

- **GIVEN** a subscription with `action = {kind: 'carrier-pigeon'}`
- **WHEN** `processEvent` dispatches the created `event_message`
- **THEN** the message SHALL be persisted `status='failed'` with a descriptive `error`
- **AND** `retryCount` SHALL remain `0` (not incremented — this is a config error, not a transient failure)

### Requirement: A subscription's retry/backoff policy MUST be independently configurable (REQ-009)

`event_subscription.retryPolicy` MUST be an optional field declaring `{baseSeconds?: int, factor?: int,
capSeconds?: int, maxRetries?: int}`, each key independently overridable (see REQ-002 for the precise
override semantics and defaults). Adding this field MUST NOT change the behaviour of any subscription that
does not set it.

#### Scenario: a subscription without retryPolicy uses the unchanged global defaults
@e2e exclude covered by `tests/Unit/Service/EventServiceNextcloudEventTest.php::testNoRetryPolicyIsByteForByteUnchanged` (phpunit); a timing rule (no retryPolicy keeps the 60s / x4 / 6h cap / 5 retries defaults) not observable in a page

- **GIVEN** a subscription with no `retryPolicy` key
- **WHEN** its deliveries fail repeatedly
- **THEN** the backoff schedule and abandon threshold SHALL be identical to this app's pre-existing
  behaviour (60s / ×4 / 6h cap / 5 retries)

### Requirement: A subscription's action dispatch MUST support a `notificaties` kind for ZGW Notificaties API publishing (REQ-010)

`EventService::attemptDelivery()`'s existing `action.kind` switch (REQ-008) MUST support a fourth value,
`notificaties`, with action shape `{kind: 'notificaties', sourceId, kanaal, hoofdObjectField?,
resourceField?, actieMap?, kenmerken?}`. Dispatch MUST proceed as follows: resolve `action.sourceId` to a
`Source` OR object (not-found handling identical to REQ-008's `synchronizationId`/`jobId` resolution —
`status='failed'`, REQ-002 failure-path bookkeeping, retryable); build the ZGW notification body via
`notificaties-api-connector` REQ-005's `buildNotificationBody`; POST it via `CallService::call($source,
'/notificaties', 'POST', ['json' => $body])`. A 2xx response is a REQ-002 success-path attempt
(`status='delivered'`); any non-2xx response or thrown exception is a REQ-002 failure-path attempt, subject
to the same backoff/abandon schedule (including any subscription-declared `retryPolicy`, REQ-009) as a
webhook or synchronization dispatch. `kind='notificaties'` MUST NOT invoke `deliverMessage` (no direct
webhook POST) and MUST NOT apply `webhook-signing` (there is no outbound HTTP request in that sense — the
notification body IS the request). An `action.kanaal` that is absent or empty is a configuration error
under `notificaties-api-connector` REQ-006's terms (not a transient failure — `retryCount` NOT
incremented), following REQ-008's existing "unrecognised kind" pattern.

#### Scenario: action.kind=notificaties publishes the ZGW notification body instead of an HTTP webhook
@e2e exclude covered by `tests/Unit/Service/EventServiceNotificatiesActionTest.php::testActionKindNotificatiesPublishesBodyOn2xx` (phpunit); an outbound delivery (action.kind=notificaties POSTs a ZGW notification via CallService) needing an external Notificaties API

- **GIVEN** a subscription with `action = {kind: 'notificaties', sourceId: '<uuid>', kanaal: 'zaken'}`
  matching an incoming event
- **WHEN** `processEvent` dispatches the created `event_message`
- **THEN** `CallService::call` SHALL be invoked against the resolved `Source` with the built ZGW
  notification body
- **AND** `deliverMessage` SHALL NOT be invoked
- **AND** on a 2xx response the message SHALL be persisted `status='delivered'`

#### Scenario: action.kind=notificaties failure follows the standard retry/backoff/abandon machine
@e2e exclude covered by `tests/Unit/Service/EventServiceNotificatiesActionTest.php::testActionKindNotificatiesFailureIncrementsRetryCount` (phpunit); an outbound delivery (a 500 from the Notificaties API follows the retry/backoff/abandon machine) needing an external Notificaties API

- **GIVEN** the same subscription AND the remote Notificaties API returns HTTP 500
- **WHEN** the dispatch runs
- **THEN** the message SHALL be persisted `status='failed'`, `retryCount` incremented, and `nextAttempt`
  scheduled per REQ-002's backoff (or the subscription's `retryPolicy`, REQ-009)
- **AND** repeated failures SHALL eventually reach `status='abandoned'` exactly as a webhook or
  synchronization dispatch would

#### Scenario: an unresolvable sourceId is a retryable failure, not a hard error
@e2e exclude covered by `tests/Unit/Service/EventServiceNotificatiesActionTest.php::testActionKindNotificatiesUnresolvableSourceIsRetryable` (phpunit); a background dispatch (an unresolvable notificaties sourceId is a retryable failure) with no screen of its own

- **GIVEN** a subscription with `action = {kind: 'notificaties', sourceId: 'missing-uuid', kanaal:
  'zaken'}`
- **WHEN** the dispatch runs
- **THEN** the message SHALL be persisted `status='failed'` with `error='source not found'`
- **AND** `retryCount` SHALL be incremented (the referenced Source may be created or corrected later —
  same treatment as an unresolvable `synchronizationId`/`jobId` under REQ-008)

### Requirement: Inbound ZGW Notificaties API notifications are normalized to CloudEvents via emitCloudEvent (REQ-011)

An authenticated, well-formed inbound ZGW notification MUST be turned into a canonical CloudEvent (handled
by `notificaties-api-connector` REQ-002's callback auth and REQ-003's body validation) via the existing
`EventService::emitCloudEvent(string $type, string $source, ?string $subject, array $data, ?string
$userId=null)` entry point — unchanged from its `peppol-access-point-connector` REQ-004 introduction. No
new `event` OR-object construction path is added; `notificaties-api-connector` REQ-003 is the second real
consumer of this generalised producer entry point (the first being `peppol-access-point-connector`'s
`nl.conduction.peppol.delivery.status`/`nl.conduction.peppol.inbound.received` events), confirming the
abstraction generalises as intended. The resulting `event` fans out through `processEvent` (REQ-001)
exactly like any other CloudEvent — a matched `event_subscription` may dispatch via `webhook`,
`synchronization`, `job` (REQ-008), or `notificaties` (REQ-010) unchanged.

#### Scenario: emitCloudEvent is the only construction path for a normalized notification
@e2e exclude a background event (a normalized inbound notification is persisted only via emitCloudEvent) with no screen of its own; asserted by PHPUnit

- **GIVEN** `notificaties-api-connector`'s `handleInboundNotification` normalizes a verified inbound
  notification
- **WHEN** it persists the resulting `event`
- **THEN** it SHALL do so exclusively via `EventService::emitCloudEvent()`
- **AND** the created `event` SHALL be indistinguishable, in storage shape, from one produced by
  `handleObjectCreated`/`handleNextcloudEvent`/any other `emitCloudEvent` caller

#### Scenario: a normalized notification fans out to every dispatch kind uniformly
@e2e exclude a background dispatch (one normalized notification fans out to webhook, synchronization and notificaties kinds) with no screen of its own; asserted by PHPUnit

- **GIVEN** three active subscriptions matching the same normalized notification event, with
  `action.kind` = `webhook`, `synchronization`, and `notificaties` respectively
- **WHEN** `processEvent` runs
- **THEN** all three SHALL receive a created `event_message` and be dispatched via their respective kind
  — the notification's origin (ZGW Notificaties API vs. an OR object mutation vs. an NC-native event) has
  no bearing on fan-out or dispatch behaviour

### Requirement: A subscription's action dispatch MAY additionally support a `mapping` kind (REQ-012)

`EventService::attemptDelivery()`'s action-dispatch switch (base spec) MUST
recognise `action.kind: 'mapping'` as a fourth valid value alongside
`webhook`, `synchronization`, and `job`, dispatching it to
`dispatchMappingAction()` (behaviour specced in `nextcloud-forms-connector`
REQ-004). `kind='mapping'` MUST NOT invoke `deliverMessage` (no direct
webhook HTTP request is made) and MUST NOT apply `webhook-signing`,
identical in posture to the existing `synchronization`/`job` kinds. Success
and failure bookkeeping MUST use the same `recordDeliverySuccess`/
`recordFailure` machinery as every other kind, so `mapping`-kind messages
are subject to the exact same retry/backoff/abandon/dead-letter/replay
behaviour (`dead-letter-replay`) as a webhook delivery. Adding this kind
MUST NOT change dispatch behaviour for any subscription whose `action.kind`
is absent or one of the three pre-existing values — 100% unchanged for
every subscription created before this requirement existed.

#### Scenario: action.kind=mapping is dispatched to dispatchMappingAction, not deliverMessage
@e2e exclude a background dispatch (action.kind=mapping goes to dispatchMappingAction, not deliverMessage) with no screen of its own; asserted by PHPUnit

- **GIVEN** a subscription with `action = {kind: 'mapping', mappingId:
  '<uuid>', sourceId: '<uuid>', endpoint: '/leads'}` matching an incoming
  event
- **WHEN** `attemptDelivery()` dispatches the created `event_message`
- **THEN** `dispatchMappingAction()` SHALL be invoked
- **AND** `deliverMessage` SHALL NOT be invoked

#### Scenario: pre-existing action kinds are unaffected
@e2e exclude a background dispatch (pre-existing action kinds dispatch unchanged) with no screen of its own; asserted by PHPUnit

- **GIVEN** subscriptions with `action.kind` absent, `'webhook'`,
  `'synchronization'`, or `'job'`
- **WHEN** each dispatches a matching `event_message`
- **THEN** dispatch behaviour is byte-identical to before this requirement
  — the switch gains one new `case`, no existing `case` or the `default`
  (unrecognised-kind) branch changes

#### Scenario: mapping-kind failures retry exactly like a webhook failure
@e2e exclude a background dispatch (a failing mapping action retries like a webhook failure) with no screen of its own; asserted by PHPUnit

- **GIVEN** a subscription with `action.kind: 'mapping'` whose dispatch
  throws
- **WHEN** the dispatch runs
- **THEN** the message is persisted `status='failed'`, `retryCount`
  incremented, and `nextAttempt` scheduled per the standard backoff (or the
  subscription's `retryPolicy`) — identical to a `synchronization`/`job`
  kind failure

### Requirement: A subscription's action dispatch MUST support a `broker` kind (REQ-013)

`event_subscription.action.kind` SHALL accept `broker`. Under it
`EventService` MUST resolve `action.brokerId` against a
`BrokerTransportRegistry` and publish the message's CloudEvent through that
transport instead of POSTing it itself.

The registry MUST hold at most one transport per id, refusing and logging a
second claim on a taken id, so a transport never quietly changes behaviour
because a later registration overwrote it.

A broker publish is a delivery attempt. Its success and failure bookkeeping
MUST be identical to REQ-002's: `recordDeliverySuccess` on success, and on
failure the incremented `retryCount`, the appended `attempts[]` entry, the
`status` and the `nextAttempt` computed from the subscription's effective
retry policy. A `brokerId` that names no registered transport, and an absent
`topic` where the transport requires one, are configuration errors and MUST be
recorded as such rather than entering the retry loop.

#### Scenario: A matched event is published to the named broker
@e2e exclude an outbound delivery (a matched event is published to the named rabbitmq broker) needing an external broker; asserted by PHPUnit; covered by `tests/Unit/Service/EventServiceBrokerActionTest.php::testAMatchedEventIsPublishedThroughTheNamedBroker` (phpunit)

- **GIVEN** an active push subscription with `action = {kind: 'broker', brokerId: 'rabbitmq', topic: 'zaken'}`
- **WHEN** a matching event is processed
- **THEN** the `rabbitmq` transport SHALL be asked to publish the event
- **AND** the message SHALL persist `status = 'delivered'`

#### Scenario: An unknown brokerId is a configuration error, not a retry
@e2e exclude a background dispatch (an unknown brokerId records a configuration error without retry) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/Service/EventServiceBrokerActionTest.php::testAnUnknownBrokerIdDoesNotRetry` (phpunit)

- **GIVEN** a subscription with `action = {kind: 'broker', brokerId: 'nothing-answers-to-this'}`
- **WHEN** a matching event is processed
- **THEN** the message SHALL record a configuration error
- **AND** `retryCount` SHALL remain 0 and `nextAttempt` SHALL be null

#### Scenario: A refused publish retries like any other failed delivery
@e2e exclude an outbound delivery (a refused broker publish sets retryCount 1 and nextAttempt) needing an external broker; asserted by PHPUnit; covered by `tests/Unit/Service/EventServiceBrokerActionTest.php::testARefusedPublishRetriesLikeAnyFailedDelivery` (phpunit)

- **GIVEN** a subscription whose transport refuses the publish
- **WHEN** a matching event is processed
- **THEN** `retryCount` SHALL be 1, an `attempts[]` entry SHALL be appended, and `nextAttempt` SHALL be set from the retry policy

### Requirement: A broker that accepted a message it delivered to nobody is a failure (REQ-014)

A transport MUST read its broker's own answer, not the HTTP status alone.

The `rabbitmq` transport MUST treat a `200` response carrying
`{"routed": false}` as a failure: the exchange accepted the message and no
queue matched it, so nothing received it. The `kafka-rest` transport MUST treat
a `200` response whose first record carries a non-null `error_code` as a
failure. Neither SHALL record a delivery.

This is the whole reason a broker publish is not a webhook POST with a
different URL. A transport that reads only the status code reports a delivery
that reached nobody, and a delivery that reached nobody looks exactly like one
that arrived.

#### Scenario: RabbitMQ routes the message to no queue
@e2e exclude an external system contract (RabbitMQ 200 with routed false is a refusal) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/Broker/BrokerTransportsTest.php::testRabbitMqRoutedFalseUnderA200IsARefusal` (phpunit)

- **GIVEN** a `rabbitmq` transport and an exchange with no queue bound to the routing key
- **WHEN** the publish returns HTTP 200 with `{"routed": false}`
- **THEN** the transport SHALL report a refusal naming the unrouted routing key
- **AND** the message SHALL NOT be recorded as delivered

#### Scenario: The Kafka REST Proxy reports a per-record error under HTTP 200
@e2e exclude an external system contract (Kafka REST Proxy 200 with a per-record error_code is a refusal) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/Broker/BrokerTransportsTest.php::testKafkaErrorCodeUnderA200IsARefusal` (phpunit)

- **GIVEN** a `kafka-rest` transport
- **WHEN** the produce returns HTTP 200 with `offsets[0].error_code = 1`
- **THEN** the transport SHALL report a refusal carrying that error
- **AND** the message SHALL NOT be recorded as delivered

#### Scenario: A routed publish is a delivery
@e2e exclude an external system contract (RabbitMQ 200 with routed true is a send) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/Broker/BrokerTransportsTest.php::testRabbitMqRoutedTrueIsAPublish` (phpunit)

- **GIVEN** a `rabbitmq` transport and an exchange bound to a queue
- **WHEN** the publish returns HTTP 200 with `{"routed": true}`
- **THEN** the transport SHALL report the publish as sent

### Requirement: CloudEvents travel in structured or binary content mode (REQ-015)

Integriq SHALL render a CloudEvent for HTTP in both content modes of the
CloudEvents HTTP Protocol Binding, and a broker subscription SHALL choose
between them with `action.contentMode`, defaulting to `structured`.

**Structured** puts the whole event in the body under
`Content-Type: application/cloudevents+json`. **Binary** puts the event's
`data` alone in the body, under the data's own content type, and carries every
other attribute as a `ce-` prefixed header: `ce-specversion`, `ce-id`,
`ce-source`, `ce-type`, and `ce-time`, `ce-subject` and
`ce-dataschema` when present. Extension attributes SHALL travel as `ce-<name>`.

A header value MUST be the attribute's string form. An attribute whose value is
not a scalar SHALL NOT be written as a header, because a header carrying
`Array` is a lie the receiver cannot detect.

#### Scenario: Binary mode moves the attributes into headers
@e2e exclude a pure rendering rule (binary content mode moves CloudEvent attributes into ce- headers) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/Broker/CloudEventHttpBindingTest.php::testBinaryModeMovesTheAttributesIntoHeaders` (phpunit)

- **GIVEN** a CloudEvent with `type = 'nl.conduction.zaak.created'` and a JSON `data` object
- **WHEN** it is rendered in binary content mode
- **THEN** the body SHALL be the `data` object alone
- **AND** `ce-type` SHALL be `nl.conduction.zaak.created`
- **AND** `Content-Type` SHALL be the data's own content type, not `application/cloudevents+json`

#### Scenario: Structured mode keeps the envelope in the body
@e2e exclude a pure rendering rule (structured content mode keeps the envelope in the body with no ce- headers) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/Broker/CloudEventHttpBindingTest.php::testStructuredModeKeepsTheEnvelopeInTheBody` (phpunit)

- **GIVEN** the same event
- **WHEN** it is rendered in structured content mode
- **THEN** the body SHALL be the whole event
- **AND** `Content-Type` SHALL be `application/cloudevents+json`
- **AND** no `ce-` header SHALL be written

#### Scenario: A non-scalar attribute is left out of the headers
@e2e exclude a pure rendering rule (a non-scalar attribute is never written as a ce- header) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/Broker/CloudEventHttpBindingTest.php::testANonScalarAttributeIsLeftOutOfTheHeaders` (phpunit)

- **GIVEN** a CloudEvent carrying an extension attribute whose value is an array
- **WHEN** it is rendered in binary content mode
- **THEN** that attribute SHALL NOT appear as a header

### Requirement: An unconfigured broker refuses rather than reporting success (REQ-016)

The registry SHALL ship a `log` transport that records the call and refuses
with "broker not configured". It SHALL never report a publish as sent.

A deployment with no broker therefore fails loudly on the first matched event
rather than accumulating `delivered` messages nothing received. This is the
dormant-seam pattern the fleet already uses for an adapter that is not yet
wired, and it exists because a silent no-op and a working integration produce
the same green.

#### Scenario: The dormant transport never reports a send
@e2e exclude a background dispatch (the dormant log transport always refuses with broker not configured) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/Broker/BrokerTransportsTest.php::testTheDormantTransportNeverReportsASend` (phpunit)

- **GIVEN** a subscription pointing at the `log` transport
- **WHEN** a matching event is processed
- **THEN** the attempt SHALL be logged
- **AND** the publish SHALL be reported as refused, never as sent

### Requirement: The app lists the broker transports it has (REQ-EBSC-001)

Integriq MUST expose `GET /api/events/brokers` returning, for every registered
broker transport, its id, label, whether it needs a topic and its content
modes, as `BrokerTransportRegistry::describeAll()` reports them. The route MUST
require the action `event.subscriptions`.

#### Scenario: the list reflects the registry
@e2e exclude an HTTP contract (GET /api/events/brokers lists the registered transports) with no screen of its own; asserted by PHPUnit
- GIVEN an instance with the RabbitMQ, Kafka REST, CloudEvents HTTP and log transports registered
- WHEN an administrator's browser calls `GET /api/events/brokers`
- THEN four entries are returned with their ids and labels, and `log` is labelled "No broker configured"

#### Scenario: the list needs the action
@e2e exclude an authorisation contract (403 on GET /api/events/brokers without event.subscriptions) needing a non-admin user; asserted by PHPUnit
- GIVEN a signed-in user outside every group allowed `event.subscriptions`
- WHEN they call `GET /api/events/brokers`
- THEN the response is 403

### Requirement: The subscription form offers broker as a delivery action (REQ-EBSC-002)

The subscription form on the Webhooks page MUST offer "Broker" as an action
kind. Choosing it MUST show a broker select fed by `GET /api/events/brokers`, a
topic field when the broker needs one, a routing key field for RabbitMQ, a
content mode select limited to that broker's content modes, and an ordering
key field. Saving MUST write `action.kind: broker` with `brokerId`, `topic`,
`routingKey`, `contentMode` and `orderingKey`.

#### Scenario: an administrator publishes case events to RabbitMQ
@e2e tests/e2e/events-broker-subscription.spec.ts
- GIVEN an administrator on the Webhooks page creating a subscription for event type `nl.zaak.created`
- WHEN they choose "Broker", pick RabbitMQ, enter exchange `zaken` and routing key `zaak.created`, and save
- THEN the stored subscription has `action.kind` `broker`, `brokerId` `rabbitmq`, `topic` `zaken` and `routingKey` `zaak.created`
- e2e: tests/e2e/events-broker-subscription.spec.ts

#### Scenario: Kafka offers only the modes it supports
@e2e tests/e2e/events-broker-subscription.spec.ts
- GIVEN the Kafka REST transport describes structured mode only
- WHEN the administrator picks Kafka
- THEN the content mode select offers structured only and the routing key field is hidden
- e2e: tests/e2e/events-broker-subscription.spec.ts

### Requirement: Broker credentials are a credential reference, resolved at publish (REQ-EBSC-003)

The form MUST store broker credentials as `protocolSettings.broker.credentialRef`
and MUST NOT offer a password or token field. At publish time `EventService`
MUST resolve the reference and pass the secret to the transport. A reference
that cannot be resolved MUST be recorded as a configuration error on the event
message and MUST NOT enter the retry loop.

#### Scenario: a publish uses the referenced credential
@e2e exclude an outbound delivery (a broker publish resolves credentialRef to the stored password) needing an external broker; asserted by PHPUnit; covered by `tests/Unit/Service/EventServiceBrokerTest.php::testARabbitMqPublishUsesTheReferencedCredential` (phpunit)
- GIVEN a broker subscription whose `credentialRef` names credential `rabbitmq-zaken`
- WHEN a matching event is dispatched
- THEN the RabbitMQ transport receives the username stored on the subscription and the password held by that credential, and the subscription object holds no secret

#### Scenario: an unknown credential fails once
@e2e exclude a background dispatch (an unknown credentialRef records a configuration error without retry) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/Service/EventServiceBrokerTest.php::testAnUnknownCredentialFailsOnce` (phpunit)
- GIVEN a broker subscription whose `credentialRef` names a credential that does not exist
- WHEN a matching event is dispatched
- THEN the event message records a configuration error and is not scheduled for retry

### Requirement: Stored broker secrets are masked on the app's subscription endpoints (REQ-EBSC-004)

The subscription endpoints of `EventsController` MUST mask `password` and
`token` under `protocolSettings.broker` the same way they mask the signing
secrets. The form MUST tell the administrator when a masked value is present
and offer a credential to replace it.

#### Scenario: an old plaintext password is not returned
@e2e exclude an HTTP contract (GET /api/events/subscriptions masks protocolSettings.broker.password) with no screen of its own; asserted by PHPUnit
- GIVEN a subscription written through the API with `protocolSettings.broker.password` set
- WHEN an administrator lists subscriptions through `GET /api/events/subscriptions`
- THEN the password is returned as a mask, never in clear

### Requirement: A broker dispatch leaves a redacted trace step (REQ-EBSC-005)

The broker is a trusted processor (Ruben, 8 Dec 2026, #2141): a broker
subscription SHALL hand the CloudEvent to the broker as is, and the operator who
configures the subscription is responsible for what it sends there. Every broker
publish that runs under a trace SHALL record one `call` step, as the webhook leg
does: the broker id, topic, routing key, content mode, the event's id, type and
source, and the configured headers as input, and the broker's answer (status,
status code, reference, detail) or the error as output, both passed through
`SensitiveFieldRegistry`. The step SHALL NOT carry the event's `data`.

#### Scenario: a published event is traced without its data
@e2e exclude a security property (the broker trace step carries no event data or BSN) not observable in a page; asserted by PHPUnit; covered by `tests/Unit/Service/EventServiceBrokerActionTest.php::testAPublishedEventLeavesARedactedTraceStepWithoutItsData` (phpunit)

- **GIVEN** a broker subscription and an event whose `data` holds a BSN
- **WHEN** the broker accepts the publish
- **THEN** the trace holds a `call` step with status `success`, the topic and the event id
- **AND** the step holds no `data` and no BSN

#### Scenario: a failed publish is traced as an error
@e2e exclude a background dispatch (a throwing broker transport leaves an error trace step and retries) with no screen of its own; asserted by PHPUnit; covered by `tests/Unit/Service/EventServiceBrokerActionTest.php::testAFailedPublishIsTracedAsAnError` (phpunit)

- **GIVEN** a broker subscription whose transport throws
- **WHEN** a matching event is processed
- **THEN** the trace holds a `call` step with status `error` and the error message
- **AND** the message is retried as before

### Requirement: Outside systems SHALL send CloudEvents to a receiver that checks and routes them (REQ-017)

Integriq SHALL offer a receiver URL per configured source that accepts CloudEvents 1.0 in
structured and binary content mode. A request SHALL carry a valid webhook signature or credential
for that source. The receiver SHALL check that `specversion`, `id`, `source` and `type` are present,
refuse an event whose `id` it already received from the same source, store the event as an `event`
object and pass it to `EventService::processEvent()`, so every matching subscription acts on it as
on an event integriq produced itself.

Rows: `evt-receive` (integriq matrix).

#### Scenario: A valid event reaches the matching subscription
- **GIVEN** a source with a receiver URL and a subscription on type `nl.example.order.created`
- **WHEN** that source POSTs a structured CloudEvent of that type with a valid signature
- **THEN** the receiver answers 202, the event is stored, and the subscription's action runs with its data
- @e2e exclude needs an outside system that signs requests with a configured source connection; covered by PHPUnit (CloudEventReceiverControllerTest, CloudEventReceiverTest)

#### Scenario: A binary-mode event is read from its headers
- **WHEN** a source POSTs the event data with `ce-specversion`, `ce-id`, `ce-source` and `ce-type` headers
- **THEN** the receiver stores the same event as it would for the structured form
- @e2e exclude needs an outside system sending signed binary-mode requests; covered by PHPUnit (CloudEventHttpBindingDecodeTest, CloudEventReceiverControllerTest)

#### Scenario: An envelope without a type is refused
@e2e exclude an HTTP contract (400 from the CloudEvents receiver on an envelope without type) needing an outside system; asserted by PHPUnit
- **WHEN** a source POSTs a CloudEvent without `type`
- **THEN** the receiver answers 400 naming the missing field and stores nothing

#### Scenario: A repeated event is not processed twice
@e2e exclude an HTTP contract (200 without reprocessing on a repeated event id from the same source) needing an outside system; asserted by PHPUnit
- **GIVEN** an event with `id` `a1` from a source was received
- **WHEN** the same source sends `a1` again
- **THEN** the receiver answers 200 without running any subscription again

#### Scenario: An unsigned request is refused
@e2e exclude an HTTP contract (401 from the CloudEvents receiver on an unsigned request) needing an outside system; asserted by PHPUnit
- **WHEN** a request reaches the receiver without a valid signature or credential for its source
- **THEN** the receiver answers 401 and stores nothing
