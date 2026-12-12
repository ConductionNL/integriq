# Tasks: nextcloud-event-hub-verification

## 1. The spike (first — it can invalidate shipped behavior)

### Task 1: Confirm Tables/Forms event class names on a live instance
- **spec_ref**: `openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/nextcloud-event-triggers/spec.md`
- **files**: none (evidence recorded here), or `lib/EventListener/NextcloudTablesEventListener.php`, `lib/EventListener/NextcloudFormsEventListener.php`, `lib/AppInfo/Application.php` if wrong
- **acceptance_criteria**:
  - GIVEN a live instance with Tables and Forms enabled WHEN a row is created/updated/deleted and a form is submitted THEN the dispatched event classes are recorded here verbatim
  - GIVEN a mismatch with what the listeners register for THEN the registrations are corrected and a unit test pins each corrected class name
- [x] Implement
  - Walked live 28 Nov 2026 on Nextcloud 34.0.6 + MariaDB, OpenRegister main, Tables 3.0.0-dev (main) and Forms 6.0.0-dev (main). Dispatched classes, verbatim: a row created through the Tables API dispatches `OCA\Tables\Event\RowAddedEvent`, an update `OCA\Tables\Event\RowUpdatedEvent`, a delete `OCA\Tables\Event\RowDeletedEvent`; a Forms submission dispatches `OCA\Forms\Events\FormSubmittedEvent` (note `Events`, plural, in Forms and `Event` in Tables). These are exactly the classes `EventListenerBindings::registerTablesListeners()`/`registerFormsListeners()` register for, and the accessors the listeners call (`getRow()`, `getForm()`, `getWebhookSerializable()`) exist on them, so no registration needed correcting. Each of the four produced its CloudEvent in the `event` schema: `com.nextcloud.tables.row.created`/`.updated`/`.deleted` with source `/nextcloud/tables`, and `com.nextcloud.forms.submission.created` with source `/nextcloud/forms`.
  - The walk found one defect on the way: a subscription created through `POST /api/events/subscriptions` (or the Webhooks page) is stored without a `status`, and the firehose gate and dispatch read only `status: 'active'`, so the Forms listener ran and stopped at `hasActiveSubscriptions() === false`. Fixed by declaring `default: "active"` on `event_subscription.status` in `lib/Settings/integriq_register.json` (OpenRegister fills declared defaults on create); walked again, the subscription came back `active` and the events above were recorded. Subscriptions already stored without a status stay as they are: activating them is left to their owner.
- [x] Test
  - No class name was wrong, so there is no corrected name to pin. `tests/Unit/Settings/EventSubscriptionStatusDefaultTest.php` pins the status default and that it equals the value both dispatch reads filter on.

## 2. Playwright

### Task 2: Family grant + self-service subscribe flow
- **spec_ref**: `openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/nextcloud-event-triggers/spec.md`
- **files**: `tests/e2e/spec-coverage/nextcloud-event-triggers.spec.ts`
- **acceptance_criteria**:
  - GIVEN an admin grants `event.subscribe-nextcloud-files` to a group via the ActionAuthMatrix editor WHEN a member self-service-subscribes to a file event THEN it succeeds
  - GIVEN an ungranted family WHEN the same user tries THEN the subscription is refused
- [x] Implement
  - `tests/e2e/spec-coverage/nextcloud-event-triggers.spec.ts`, "family grant and self-service subscribe": the administrator ticks `event.subscribe` and `event.subscribe-nextcloud-files` for the group in the ActionAuthMatrix editor on integriq's admin settings page and saves (the PUT answers 200, and the stored matrix grants both and not Calendar). A member then subscribes to a Files event (200), and is refused with 403 for Calendar alone and for Files plus Calendar. The matrix is put back afterwards. Direct calls to the matrix route now carry the session's request token, because the route has no `#[NoCSRFRequired]`.
- [x] Test (written, runs in nightly; run live 25 Nov 2026 on NC 34 + MariaDB: `tests/e2e/spec-coverage/nextcloud-event-triggers.spec.ts` 7/7 and `integriq-nextcloud-event-triggers` Newman 29/29)
  - Written, not run here (it needs a live instance); runs in nightly.

### Task 3: Action-type picker in the subscription modal
- **spec_ref**: `openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/nextcloud-event-triggers/spec.md`
- **files**: `tests/e2e/spec-coverage/nextcloud-event-triggers.spec.ts`
- **acceptance_criteria**:
  - GIVEN the subscription modal WHEN synchronization, job or webhook is chosen THEN the matching target picker renders and the saved subscription carries the chosen `action`
  - GIVEN the subscription modal WHEN "Flow" is chosen and a flow is picked THEN the saved subscription carries `action: {kind: "flow", flowId}` (moved here from `nc-events-start-or-flows` task 4 when that change archived on 2026-09-28; the picker itself is covered by `tests/vitest/subscriptionFlowAction.spec.js`)
- [x] Implement
  - Same file, "the action-type picker": in the Webhooks page's Add Webhook modal, picking Synchronization, Job or Flow shows the target picker and Webhook shows none. A subscription saved with each kind carries it as stored (`synchronizationId`, `jobId`, `{kind: "webhook"}`, `flowId`); this half goes through the API so it holds without a synchronization, job or flow on the instance.
- [x] Test (written, runs in nightly; run live 25 Nov 2026 on NC 34 + MariaDB: `tests/e2e/spec-coverage/nextcloud-event-triggers.spec.ts` 7/7 and `integriq-nextcloud-event-triggers` Newman 29/29)
  - Written, not run here (it needs a live instance); runs in nightly.

## 3. Newman

### Task 4: Subscription API scenarios
- **spec_ref**: `openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/nextcloud-event-triggers/spec.md`
- **files**: `tests/postman/` (existing collection)
- **acceptance_criteria**:
  - GIVEN the collection runs THEN subscribe with `action` and `retryPolicy` round-trips, an ungranted non-admin gets `403` per family, and delivery status is readable
- [x] Implement
  - `tests/postman/integriq-nextcloud-event-triggers.postman_collection.json` (beside the main collection, as the other per-change collections are): a subscription sent with `action` and `retryPolicy` is checked in the subscribe answer, the stored `event_subscription` object and the list; a member of a group granted `event.subscribe` but no `event.subscribe-nextcloud-<family>` action is refused with 403 for Files, Calendar, Tables and Forms, while a type outside the four passes; the subscription's messages are read and each carries a status of the delivery lifecycle, and an unknown subscription is 404. The action matrix is read first and put back, and the member, group and subscriptions are removed.
- [x] Test (written, runs in nightly; run live 25 Nov 2026 on NC 34 + MariaDB: `tests/e2e/spec-coverage/nextcloud-event-triggers.spec.ts` 7/7 and `integriq-nextcloud-event-triggers` Newman 29/29)
  - Written, not run here (it needs a live instance); runs in nightly.

## 4. Docs

### Task 5: "Nextcloud event triggers" documentation page
- **spec_ref**: `openspec/changes/archive/2026-07-15-nextcloud-event-hub/specs/nextcloud-event-triggers/spec.md`
- **files**: `docs/`, `docs/images/`
- **acceptance_criteria**:
  - GIVEN `docs/` THEN a page covers the four event families, filtering, the three action kinds, retry policy and self-service gating, with a screenshot of the matrix editor's event-family rows
  - Page written: `docs/features/nextcloud-event-triggers.md` (the four families with their types, sources and data, filtering with the five dialects, the action kinds including flow, the retry defaults and `retryPolicy`, dead letters, and the two-layer per-family gate with a worked example), plus a row in `docs/features/README.md`. Facts checked against `EventService::doesEventMatchSubscription()`, `evaluateFilters()`, `resolveRetryPolicy()`, `lib/actions.seed.json` and `appinfo/routes.php`. Still owed: the screenshot of the matrix editor's event-family rows, which needs a running instance, so the task stays open.
  - Screenshot taken 28 Nov 2026 on Nextcloud 34.0.6 + MariaDB (admin settings, Action authorization matrix, Events section) and committed as `docs/static/screenshots/features/nextcloud-event-triggers-matrix.png`, embedded in the example section of the page.
- [x] Implement
- [x] Test
  - Page and screenshot checked against the running instance: the four `event.subscribe-nextcloud-*` rows render beside `event.subscribe`, admin only by default, as the page states.

## Verification
- [x] All tasks checked off
- [x] Manual testing against acceptance criteria
  - Task 1 walked live 28 Nov 2026 (Tables/Forms on NC 34 + MariaDB), tasks 2 to 4 run live 25 Nov 2026 (e2e 7/7, Newman 29/29), task 5 screenshot taken on the running instance.
- [x] Code review against spec requirements
  - Reviewed 29 Nov 2026 by a lane other than the one that walked the tasks, requirement by requirement against `openspec/specs/nextcloud-event-triggers/spec.md`. REQ-001, REQ-003, REQ-005 and REQ-006 hold as specified. Fixed in this PR: REQ-004, a Forms event's `subject` was the form id, now the submission id (the form id only when the event serializes no submission; `NextcloudFormsEventListenerTest`); REQ-002, the calendar payload never carried `summary`/`dtstart`/`dtend`, now read from the event's `calendardata` by `CalendarObjectFields` (first VEVENT or VTODO, nested VALARM skipped, dates as stored; `CalendarObjectFieldsTest`, `NextcloudCalendarEventListenerTest`). Docs corrected: the Tables/Forms class names are confirmed, not pending; a Nextcloud event has no organisation and matches subscriptions of any organisation; the webhook kind posts to the subscription's `sink` only; `exact`/`prefix`/`suffix` read top-level attributes, so the path examples moved to `expression`/`jsonlogic`.
  - Found, not changed here (access control, queued for Ruben in COORDINATOR-QUEUE.md): the REQ-005 per-family gate keys on `types[]` only, so a non-admin holding `event.subscribe` who leaves `types` empty, or sets only `source: "/nextcloud/files"`, receives every Nextcloud event family.

## Tests (company-wide ADR-009)
- [x] All tests pass (`composer test`, `newman run`, Playwright suite)
  - Newman and Playwright pass (25 Nov). `composer test` carried development's inherited failures (2 errors, 4 failures, none in this change's files) until #4063 fixed them. PHPUnit on development a63311cc (28 Nov 2026, after #4063): Tests 11207, 0 errors, 0 failures; exit code 1 only for 4 warnings/6 deprecations, no failing test.
