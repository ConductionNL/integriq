---
status: done
---

# app-shell-and-logs-ui Specification

## Purpose
Provides the Integriq application shell and log viewer UI. The root component resolves the current user's effective permissions (injecting an admin marker when applicable) and supplies an app-scoped translate adapter, a modal host opens test-mapping, add-endpoint-rule and run/test dialogs in response to a shared event bus, and a unified log index page lists, paginates, and drills into call, endpoint, job, and sync logs.


## Requirements

### Requirement: App-shell permission resolution and translate adapter (REQ-SHELLUI-001)

The root component SHALL resolve the current user's effective permission list —
injecting an `admin` marker when Nextcloud reports the user as an admin (since the
boolean admin flag is not present in the permissions array) — and SHALL provide a
translate adapter that closes over the app id for the design-system components.

#### Scenario: Admin marker injection
@e2e exclude a server-side rule (computation, validation, authorisation or storage) with no screen of its own
- WHEN the current user is a Nextcloud admin
- THEN `permissions` returns the base permission array with `'admin'` appended

#### Scenario: Translate adapter
@e2e exclude a server-side rule (computation, validation, authorisation or storage) with no screen of its own
- WHEN a design-system component calls the injected translate function with a key
- THEN `translateForApp` returns the integriq-scoped translation (or the key on miss)

Notes: `App.vue` (2).

### Requirement: Modal-host event bus (REQ-SHELLUI-002)

The modal host SHALL subscribe to the modal event bus on mount and unsubscribe on
destroy, and open/close the test-mapping and add-endpoint-rule v2 modals in response
to bus events, carrying the event payload (mapping / endpoint) into the modal state.

#### Scenario: Opening a modal via the bus
- WHEN an `open test mapping` / `open add endpoint rule` event fires
- THEN `openTestMapping` / `openAddEndpointRule` sets the corresponding modal open with its payload
- @e2e exclude covered by `tests/vitest/modalHostEvents.spec.js::%s opens %s with its payload, and its close empties it again` (vitest); the cases for EVENT_OPEN_TEST_MAPPING and EVENT_OPEN_ADD_ENDPOINT_RULE emit on the modal bus and assert TestMappingModal / AddEndpointRuleModal open with the mapping / endpoint payload

#### Scenario: Bus lifecycle
@e2e exclude a server-side rule (computation, validation, authorisation or storage) with no screen of its own
- WHEN the host mounts it subscribes; WHEN it is destroyed `beforeDestroy` unsubscribes

Notes: `ModalHost.vue` (6).

### Requirement: Log pages render via the shared declarative logs-page component (REQ-SHELLUI-003)

Every log route MUST be declared in the manifest as a `"type": "logs"` page resolved by the shared `CnLogsPage` component.

Specifically, `SourceLogs`, `EndpointLogs`, `JobLogs`, `SynchronizationLogs`,
and `CloudEventLogs` MUST each be declared in the manifest
(`src/manifest.json` / `src/manifest.d/*.json`) with a `{ register, schema }`
config, resolved by `@conduction/nextcloud-vue`'s shared `CnLogsPage`
component. Integriq MUST NOT ship its own bespoke log-index Vue component
or per-`logType` pinia store wiring for this purpose — that responsibility
belongs to the shared nc-vue component per ADR-036.

#### Scenario: All five log routes resolve through the manifest, not a bespoke wrapper

@e2e tests/e2e/job-logs-page.spec.ts
- **GIVEN** the manifest declares `SourceLogs`, `EndpointLogs`, `JobLogs`,
  `SynchronizationLogs`, and `CloudEventLogs` as `"type": "logs"` pages
- **WHEN** a user navigates to any of these five routes
- **THEN** the page renders via `CnLogsPage` reading directly from the
  declared OR `{register, schema}` — no integriq-owned wrapper component
  is in the render path

#### Scenario: No dead per-logType wrapper code ships in the repo
@e2e exclude a server-side rule (computation, validation, authorisation or storage) with no screen of its own

- **GIVEN** the fleet's dead/stub-code review (`hydra-gate-stub-scan`)
- **WHEN** it scans `src/views/` for components not referenced by any manifest
  entry
- **THEN** it finds no orphaned log-index wrapper component

### Requirement: Shared run/test modal for row actions (REQ-SHELLUI-004)

The `Run now` and `Test` row actions SHALL open a shared modal rather than
firing the request directly, on both the Synchronizations and the Jobs index,
and that modal SHALL own both the request and the rendering of its result. The
`runSynchronizationHandler`, `testSynchronizationHandler`, `runJobHandler` and
`testJobHandler` handlers SHALL do nothing but emit `open-run-action` on the
modal bus (REQ-SHELLUI-002) with `{ target, mode, item }`; they SHALL NOT call
the backend and SHALL NOT raise a toast.

All entity-specific knowledge — endpoint, request body, option switches, result
shape and log link — SHALL live in per-`(target, mode)` descriptors, so the
modal component itself contains no reference to synchronizations or jobs and a
further runnable entity is added by adding a descriptor.

The modal SHALL gate the request behind an options step: it opens showing the
descriptor's switches with an explanation of each, and issues no request until
the user confirms. This is the only surface through which the `force`,
`forceDeletion` and `forceRun` flags the endpoints accept can be set.

A switch that cannot take effect SHALL be disabled and SHALL explain why rather
than what it would have done.

#### Scenario: the run is gated, not fired on menu click

- **WHEN** the user picks `Run now` on a synchronization row
- **THEN** the modal opens on its options step
- **AND** no request has been sent

- @e2e exclude covered by `tests/vitest/actionHandlers.spec.js::fires no request and no toast — the modal owns both` and `tests/vitest/v2ActionModals.spec.js::opens a synchronization run on its options step and sends nothing until Run` (vitest); the Run now handler only emits open-run-action with the row, and RunActionModal opened on synchronization/run shows its options step with the force-deletion switch and has sent no request and no toast

#### Scenario: test mode re-routes to the test endpoint

- **GIVEN** the Run modal for a synchronization
- **WHEN** the user turns on `Test mode` and runs
- **THEN** the request goes to `POST /api/synchronizations/{id}/test`, not to
  `/run` with `test: true`
- **AND** so a user authorized for `synchronization.test` but not
  `synchronization.run` is not refused an operation they may perform
- @e2e exclude covered by `tests/vitest/runTargets.spec.js::re-routes to /test when test mode is on, so the test permission applies` (vitest); with Test mode on the synchronization run descriptor posts to /apps/integriq/api/synchronizations/9/test with no test flag, so the route's synchronization.test check applies instead of /run's

#### Scenario: force deletion is withheld where it provably does nothing

- **GIVEN** a synchronization whose `syncMode` is `incremental`
- **WHEN** the Run modal renders
- **THEN** the `Force deletion` switch is disabled, explaining that deletion
  detection is off entirely in incremental mode and that `forceDeletion`
  overrides only the ratio guard, not that block
  (`synchronization-engine` REQ-018)
- **AND** it is absent altogether when `Test mode` is on, a dry run having no
  deletions to guard
- @e2e exclude covered by `tests/vitest/runTargets.spec.js::is disabled on an incremental synchronization, where it provably does nothing` and `tests/vitest/runTargets.spec.js::is hidden entirely once test mode is on` (vitest); the forceDeletion option is disabled for syncMode incremental with a note that deletion detection is switched off and force deletion cannot override it, and is not among the visible options in test mode

#### Scenario: the returned run log is rendered

- **WHEN** a synchronization run returns its log
- **THEN** the modal shows the six `result.objects` counters, the execution
  time, and the contract/contract-log counts
- **AND** `result.contracts` / `result.logs` are rendered as counts with a link
  to the filtered logs page, never as inline detail — the engine returns them
  as uuid references, not embedded objects
- @e2e exclude covered by `tests/vitest/runTargets.spec.js::renders the six object counters in engine order` and `tests/vitest/runTargets.spec.js::shows the execution time and the contract and log counts, linking to the filtered logs` (vitest); the run sections hold the six counters, the execution time and the Contracts / Contract logs counts (no uuid inline), and View full log goes to SynchronizationLogs filtered on synchronizationId

#### Scenario: a guarded cleanup pass is explained, not hidden behind "deleted: 0"

- GIVEN a run whose deletion-ratio guard tripped
- WHEN the result renders
- THEN it states that nothing was deleted and why, with the candidate count,
  the computed share and the threshold, ahead of the counters — where
  `deleted: 0` beside a large `found` would otherwise read as a clean no-op
- AND it offers a one-click re-run with `forceDeletion` pre-set, which still
  passes through the options step rather than firing straight away
- AND that offer is withheld for the `incremental_mode` and `fetch_incomplete`
  guards, which `forceDeletion` cannot override
- @e2e exclude covered by `tests/vitest/runTargets.spec.js::explains a tripped ratio guard ahead of the counters, with its figures` (vitest); a run whose deletionGuard tripped on the ratio renders the deletionGuard warning section FIRST, ahead of the counters, with candidate count 15 / 100, share 15% and threshold 10%

#### Scenario: a job that did not run is not reported as having run

- **GIVEN** a job that is not yet due, run with force off
- **WHEN** the endpoint answers with literal JSON `null` (`job-scheduling`
  REQ-002)
- **THEN** the modal reports that nothing was executed and why
- @e2e exclude covered by `tests/vitest/runTargets.spec.js::reports a literal null body as "nothing ran", not as success` (vitest); the job run descriptor classifies a literal null answer as a warning whose text says Nothing was executed, not as a success

#### Scenario: the job force-run action does not claim to be a dry run

- **GIVEN** `JobsController::test()` is `run()` with `forceRun` forced on and
  the engine has no dry-run mode for jobs at all
- **WHEN** the Jobs row action and the modal it opens are labelled
- **THEN** neither describes the operation as a test or a dry run
- **AND** the modal states that the job executes for real
- @e2e exclude covered by `tests/vitest/jobForceRunNotDryRun.spec.js::never calls the forced job run a test or a dry run, and says it executes for real` (vitest); the job/test run descriptor's title, run label, intro and option texts never say test or dry run (only the explicit denial), and the intro says the job executes for real; no Jobs row action in this app's manifest names the handler

Notes: `src/modals/v2/RunActionModal.vue` (the generic shell),
`src/modals/v2/runTargets.js` (the four descriptors),
`src/handlers/actionHandlers.js` (the four emitters). Replaces the toast-only
handlers and the dead pre-manifest `Job/RunJob.vue`, `Job/TestJob.vue`,
`Synchronization/RunSynchronization.vue` and
`Synchronization/TestSynchronization.vue`.

The guard reporting reads `result.objects.deletionGuard`
(`{ guarded, reason, ratio, threshold, candidateCount, totalContracts }`),
which `SynchronizationService` already populates alongside the event it
dispatches and the NC warning it logs. It is null when the cleanup pass never
ran — a dry run skips deletion entirely rather than guarding it — which is not
the same as `guarded: false` and must not be reported as a guarded run.

### Requirement: A logs page reached from a parent row action SHALL be scoped to that parent (REQ-SHELLUI-005)

A "View logs" affordance that carries a parent's identity MUST land the
destination logs page filtered to that parent, and the destination MUST render
the log schema's own fields rather than a generic default.

Concretely:

1. The query-param key a `VIEW_LOGS_TARGETS` entry pushes MUST name the property
   the log rows are actually **written** with, not merely a property the schema
   declares. `CnLogsPage` forwards every non-`_`-prefixed `$route.query` entry to
   OpenRegister as a property filter, so a key no writer sets matches nothing.
2. The destination page MUST apply that query param as a filter on its first
   fetch, and MUST re-apply it when the query changes on the same path.
3. A `type: "logs"` page MUST NOT render columns that do not exist on its
   schema. It satisfies this either by declaring `config.columns`, or by relying
   on the shared component deriving them from the loaded schema.
4. Log listing MUST be paginated and sortable server-side, so a job with a large
   log history does not render every row in one table.

#### Scenario: The row action pushes the field the writer persists

- **GIVEN** `JobService::saveJobLog()` persists the executing job's uuid as
  `jobId`
- **WHEN** the Jobs index "View logs" row action builds its route
- **THEN** it pushes `?jobId=<uuid>`, not `?job=<uuid>`
- **AND** the run/test modal's "View full log" link pushes the same key, both
  being built from the one `VIEW_LOGS_TARGETS` entry
- @e2e exclude covered by `tests/vitest/actionHandlers.spec.js::maps each filterable actionId to its destination route and field` and `tests/vitest/runTargets.spec.js::matches the route + query pair the "View logs" row action uses` (vitest); view-job-logs pushes JobLogs with query jobId, and the job run modal's logsLink answers the same JobLogs / jobId pair from logsLocation()

#### Scenario: The logs page lands scoped to one job

- **GIVEN** a register holding `job_log` rows for several jobs
- **WHEN** the user opens `/jobs/logs?jobId=<uuid>`
- **THEN** the request carries `jobId=<uuid>` as a filter
- **AND** only that job's entries are listed

#### Scenario: A query change on the same path re-scopes the list
@e2e exclude a server-side rule (computation, validation, authorisation or storage) with no screen of its own

- **GIVEN** `/jobs/logs?jobId=<a>` is already mounted
- **WHEN** a navigation replaces the query with `?jobId=<b>`
- **THEN** the list re-fetches once with the new filter, without a remount

#### Scenario: Reserved list params are not mistaken for filters
@e2e exclude a server-side rule (computation, validation, authorisation or storage) with no screen of its own

- **WHEN** the query contains `_page`, `_limit`, `_search` or `_order`
- **THEN** those are consumed as list params and MUST NOT be forwarded as
  property filters

#### Scenario: Every rendered column exists on the schema

@e2e tests/e2e/logs-columns-on-schema.spec.ts
- **WHEN** any `type: "logs"` page renders
- **THEN** each column resolves against a real property of its schema (or its
  `@self` block)
- **AND** no column renders empty for every row because the property does not
  exist — specifically, the generic `timestamp` / `actor` / `action` / `target` /
  `details` set MUST NOT be used for an OpenRegister-backed log schema that
  declares none of them

#### Scenario: An unfilterable log page lists everything rather than nothing

@e2e tests/e2e/cloud-event-view-logs.spec.ts
- **GIVEN** a log schema whose stored rows carry no field linking back to the
  parent (synchronization logs persist no synchronization FK; `call_log`
  declares no event FK)
- **WHEN** the "View logs" affordance for that parent is used
- **THEN** it navigates to the UNFILTERED page
- **AND** it MUST NOT push a query param that matches nothing, which would
  render an empty table — strictly worse than listing everything
- **AND** the reason is recorded alongside the route table, so the param can be
  restored when the writer starts persisting the field

#### Scenario: A log whose detail surface is a real page navigates to it

@e2e tests/e2e/trace-row-detail-page.spec.ts
- **GIVEN** a log type with a purpose-built detail page (`execution_trace` →
  `TraceDetail`, which renders a step timeline and owns a Replay action)
- **WHEN** a row is clicked
- **THEN** the page opens, rather than a generic read-only dialog
- **AND** a declarative key naming that page MUST be one the component actually
  reads — a config key no prop consumes is dead config, not configuration

#### Scenario: A nested log payload is reachable, not truncated into a cell

@e2e tests/e2e/job-logs-page.spec.ts
- **GIVEN** a `job_log` entry whose `stackTrace` holds several frames and whose
  `arguments` holds an argument map
- **WHEN** the row is rendered
- **THEN** the table shows a summary (a frame count), not a truncated JSON blob
- **AND** the full frame list and argument map are reachable from the row

Notes: `src/handlers/logTargets.js` (the one route/param table, read by both
`handlers/actionHandlers.js::viewLogsHandler` and `modals/v2/runTargets.js`), the
`JobLogs` `config` in `src/manifest.json`, and — for the shared behaviour —
`@conduction/nextcloud-vue`'s `CnLogsPage` plus `utils/routeFilters.js`.

Requirement 3 is met for `JobLogs` by explicit `config.columns` and for the
remaining log pages by `CnLogsPage` forwarding the loaded schema to
`CnDataTable`, which derives columns from it.

Every param was verified against a populated instance rather than inferred from
the schema — `total` per filter: `source` 11 of 15, `endpoint` 0 of 0 (correct;
no inbound rows exist yet), `jobId` 3 of 5, `synchronization` 0 of 10, `event`
0 of 15.

The synchronization case turned out to be a backend defect rather than a
UI-layer one and was fixed at source: OpenRegister returns an object's
identifier as `id` and exposes no top-level `uuid`, so
`SynchronizationService`'s three `$synchronization['uuid']` reads all resolved
to null — the run-log FK (stripped by `normalize()`, since it drops nulls), a
sync trace's `entryPointId`, and the HITL approval gate's key. With the FK
persisted, `view-synchronization-logs` uses `queryParam: 'synchronizationId'`.
Rows written before the fix keep no link and stay unattributable.

`event` remains `queryParam: null` — `call_log` declares no event property at
all, so requirement 1 is satisfied there by navigating unfiltered until a
usable field exists.

### Requirement: Every log page declares its filter controls (REQ-LOGF-001)

The manifest MUST declare `filterControls` on `SourceLogs`, `EndpointLogs`,
`JobLogs`, `SynchronizationLogs`, `CloudEventLogs` and `Traces`. Each MUST
include a status control where the schema has a status, a subject picker for
the page's owning object, and a date range over the page's time column. The
three `call_log` pages MUST also include a direction control. The keys MUST be
the same query keys the "View logs" row actions send.

#### Scenario: an administrator finds last night's failed source calls
@e2e tests/e2e/observability-log-filters.spec.ts
- GIVEN an administrator on the source logs page
- WHEN they pick status "Server error", source "BRP Haal Centraal" and a range from yesterday 18:00 to today 08:00
- THEN only outbound calls to that source with a status of 500 or higher in that window are listed
- e2e: tests/e2e/observability-log-filters.spec.ts

#### Scenario: a row action and a picker agree
@e2e tests/e2e/observability-log-filters.spec.ts
- GIVEN an administrator who chose "View source logs" on a source
- WHEN the source logs page opens
- THEN the source picker shows that source and the list is filtered by it
- e2e: tests/e2e/observability-log-filters.spec.ts

#### Scenario: traces filter by entry point and status
@e2e tests/e2e/observability-log-filters.spec.ts
- GIVEN an administrator on the traces page
- WHEN they pick entry point `sync` and status `failed`
- THEN only failed synchronization traces are listed
- e2e: tests/e2e/observability-log-filters.spec.ts

### Requirement: A filtered view is a link (REQ-LOGF-002)

Changing a filter control MUST write the filter to the page address, and
opening that address MUST restore the same controls and the same list.

#### Scenario: a colleague opens the same view
@e2e tests/e2e/observability-log-filters.spec.ts
- GIVEN an administrator who filtered the job logs by level `error` and a job
- WHEN they send the address to a colleague who opens it
- THEN the colleague sees the same controls set and the same rows
- e2e: tests/e2e/observability-log-filters.spec.ts

### Requirement: Source and endpoint logs show only their own direction (REQ-LOGF-003)

`SourceLogs` MUST be scoped to `call_log.direction` `outbound` and
`EndpointLogs` to `inbound` through the page's `filter`, which a query
parameter cannot override.

#### Scenario: an inbound call is not a source log
@e2e tests/e2e/observability-log-filters.spec.ts
- GIVEN an inbound call to an endpoint and an outbound call to a source in the call log
- WHEN an administrator opens the source logs page
- THEN only the outbound call is listed
- e2e: tests/e2e/observability-log-filters.spec.ts
