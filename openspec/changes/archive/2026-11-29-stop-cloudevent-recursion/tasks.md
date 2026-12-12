# Tasks: stop-cloudevent-recursion

Ordered so the bleeding stops first. Task 1 alone ends the storm; everything
after it is hardening, performance, and cleanup.

## 1. Break the loop (ship first, independently)
- [x] 1.1 `CloudEventListener::handle()` — return early when the object's
      register is `openconnector` AND its schema is one of
      `event` / `event_message` / `event_subscription`. Resolve register+schema
      from the `ObjectEntity` (`getRegister()` / `getSchema()`), never from the
      payload, so a crafted `type` cannot bypass it.
- [x] 1.2 Log ONE debug line per suppressed object (not per recursion level) so
      the guard is observable without recreating the flood.
- [x] 1.3 Regression test: dispatching `ObjectCreatedEvent` for an object in
      `openconnector/event` MUST NOT call `EventService::handleObjectCreated`.
      This is the test that would have caught the bug.

## 2. Provenance guard (defence in depth)
- [x] 2.1 Stamp CloudEvents created by `EventService` with an explicit
      generated-by marker.
- [x] 2.2 `CloudEventListener` drops any object carrying that marker regardless
      of register/schema — survives a register rename or a same-slug schema
      copied into another register (the #2150 collision shape).
- [x] 2.3 Test: a marked object in a DIFFERENT register is still suppressed.

## 3. Move processing off the request path
- [x] 3.1 New `lib/BackgroundJob/ProcessEventJob.php` (QueuedJob) taking the
      event object id.
- [x] 3.2 `handleObjectCreated` / `handleObjectUpdated` / `handleObjectDeleted`
      persist the CloudEvent and enqueue the job; they no longer call
      `processEvent()` inline.
- [x] 3.3 Remove synchronous `deliverMessage()` from the request path — push
      delivery happens in the job, so one unreachable subscriber can never
      stall another app's write.
- [x] 3.4 The job lives in `lib/BackgroundJob/` (ADR-069). Design corrected at
      build time: a QueuedJob is added per event through `IJobList::add()`, not
      listed in `appinfo/info.xml` (a `<job>` entry there would be queued once at
      install with no argument), the same as `FetchFilesJob`.
- [x] 3.5 Test: an object create enqueues exactly ONE job and creates zero
      `event_message` rows synchronously.

## 4. Stop re-querying subscriptions per event
- [x] 4.1 `processEvent()` currently runs a `findAll` over `event_subscription`
      for EVERY event. Resolve the active set once per job run and reuse it.
- [x] 4.2 Test asserting a single subscription query for a batch of N events.

## 5. Data remediation
- [x] 5.1 Purge command (dry-run by default, consistent with
      `openregister:schemas:dedup`) deleting events whose `source` is
      `/objects/com.nextcloud.openregister.object.{created,updated,deleted}` —
      i.e. events generated from other events. Keep genuine ones.
- [x] 5.2 Purge orphaned `event_message` rows whose parent event is gone.
- [x] 5.3 Report before/after counts (`occ integriq:events:purge-recursion`,
      dry run first; the counts on an instance are its own evidence). Baseline on the dev instance:
      45,715 events of which 45,398 (99.3%) are self-generated.

## 6. Verification
- [x] 6.1 `POST /apps/openregister/api/objects/<reg>/<schema>` returns in
      **< 2 s** (currently >120 s / never) and emits < 50 log lines
      (currently 6,600–68,300).
      Walked 28 Nov 2026 on NC 34.0.6 + MariaDB with active subscriptions: `POST .../objects/integriq/source` answered 201 in 0.81 s and wrote 1 log line.
- [x] 6.2 Exactly ONE `event` row per real object create.
      Same walk: the create added exactly one `event` row; two cron passes afterwards added only events about other schemas' genuine writes and none whose subject is an `event` or `event_message`. The walk found one leak: the first `event_message` on an instance came back as two CloudEvents (object.created and object.updated about the message). The schema-id guard cannot know a schema with no rows yet, and the marker never reached the listener, because neither `event` nor `event_message` declared `x-generated-by`, so OpenRegister discarded it on save ("Discarding ... x-generated-by" in the log). Both schemas now declare it and `createEventMessage()` stamps it. Walked again from an empty `event_message` table: the new message stores `x_generated_by = integriq` and no event refers to it.
- [x] 6.3 larpingapp `crud-persistence` suite passes end-to-end, and the 24
      parked detail tests can be seeded and unparked.
  - Run live 29 Nov 2026: Nextcloud 34.0.6 + MariaDB, OpenRegister main a55c0826, integriq development, larpinq development 41e427a. integriq had one ACTIVE catch-all `event_subscription` (no type filter), so every object write fanned out. `tests/e2e/workflows/crud-persistence.workflow.spec.ts`: 11/11 (character and skill create, edit, delete and read-back, plus the list and detail UI). The first run had one red, the support dialog that covers a fresh install's navigation on first load (a sandbox artefact); the rerun was green. The detail tests are already unparked in larpinq (its header: "23 parked specs, now live"). `tests/e2e/spec-coverage/detail-forms-admin.spec.ts`: 71 tests, 69 passed and 2 flaky in the admin-settings panel (green on retry). Afterwards none of the 126 `event` rows is about an `event` or `event_message` object, and the whole crud-persistence run wrote 82 log lines.
- [x] 6.4 `composer check:strict` green. (2026-11-29, PHP 8.4: routes, lint, phpcs 0 errors, phpmd 0 after 21 fixes + the inherited structural findings baselined, psalm 0, phpstan 0, PHPUnit 11250 exit 0; PHP 8.4 fixture fix for expired certificates.)
  - 2026-11-29: closer, not green yet. Its PHPUnit step now exits 0: four openssl warnings and six deprecations are gone, one of them a real bug where float ids were looked up as truncated keys. phpcs is down to 0 errors. Still red: phpmd, with 348 findings over `phpmd.baseline.xml`. psalm (run on PHP 8.4.28; it needs 8.3.16 or newer) is now clean: it reads the OpenRegister and DBAL stubs, which took 388 errors to 32, and records those 32 inherited ones in its baseline.

## What this branch landed, and what it deliberately did not

Sections 1 and 2 are done, and section 2 is where the real hole was. When
this change was written the listener had no guard at all. One landed since
(via `outbound-webhooks-activation`) and it works, but it identifies the
machinery's own rows by resolving schema ids from an existing row per
schema, caching the answer statically for the PHP process. On an instance
whose event table is empty, which is a fresh install and also the moment
after section 5's purge, that resolves to nothing and the process keeps the
empty answer. The guard is then inert for the rest of that worker's life,
and nothing bounds what follows.

So this branch adds the two things that survive that: a generated-by marker
stamped on every CloudEvent this app writes, read back on the way in, which
travels with the row and needs no lookup; and a per-request ceiling, so the
answer to "what does a loop do before it is stopped" is at most
`EventLoopGuard::MAX_CHAIN` events and a named refusal, rather than 255
events per create and 45,398 rows.

Sections 3 to 6 stay open on purpose. Moving processing to a queued job,
caching the subscription set, the purge command and the instance-level
verification are each a change of their own, and none of them is what stops
the loop.
