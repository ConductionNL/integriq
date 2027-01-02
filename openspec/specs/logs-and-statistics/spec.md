---
status: done
---

# logs-and-statistics Specification

## Purpose
Exposes the log, statistics, and retention-management APIs for Integriq. It lists, retrieves, and deletes synchronization and per-source call logs, aggregates per-level log statistics and CSV exports, reads and updates app-wide retention settings, and reports instance-wide totals and sizes while rebasing log expiry dates with database-vendor-aware SQL.


## Requirements

### Requirement: Synchronization log listing, retrieval and deletion (REQ-001)

The system MUST provide listing, retrieval and deletion of synchronization logs as follows.
`LogsController::index(?int $limit = 20, ?int $offset = 0, ?string
$level = null, ?string $message = null, ?string $synchronizationId =
null, ?string $dateFrom = null, ?string $dateTo = null): JSONResponse`
MUST query OR for `register=openconnector, schema=synchronization_log`
merged with the supplied filters, paginate with the given limit and
offset, and return:

```json
{
  "results": [<logs>],
  "pagination": { "page": <currentPage>, "pages": <totalPages>, "results": <countOnPage>, "total": <total> }
}
```

`LogsController::show(string $id): JSONResponse` MUST `find` by id
under the same register/schema and return the log's `getObject()` array
on success, or `404 { error: 'Log not found' }` on missing.

`LogsController::destroy(string $id): JSONResponse` MUST resolve the
log by id and call `deleteObject($log->getUuid())`. On success it MUST
return `{ message: 'Log deleted successfully' }`; on missing,
`404 { error: 'Log not found or could not be deleted' }`.

All three carry `@NoAdminRequired` + `@NoCSRFRequired` at the route layer, and
MUST delegate the authorization decision to `ActionAuthService::requireAction()`
on the actions `log.index`, `log.show` and `log.destroy` respectively,
answering `403 { error: <the refusal message> }` when it throws.

#### Scenario: list with level filter
@e2e exclude a controller contract (LogsController::index forwarding level/limit/offset filters to OpenRegister and returning pagination) with no screen of its own; asserted by PHPUnit

- **GIVEN** `?level=error&limit=10&offset=0`
- **WHEN** `index(...)` is called
- **THEN** OR is queried with `filters: { register, schema, level: 'error' }, limit: 10, offset: 0`
- **AND** the response carries `pagination.page == 1`

#### Scenario: show non-existent log
@e2e exclude an HTTP contract (404 { error: 'Log not found' } on GET /api/logs/{id} of a missing log) with no screen of its own; asserted by PHPUnit

- **WHEN** `show('does-not-exist')` is called
- **THEN** the response status is 404
- **AND** the body is `{ error: 'Log not found' }`

#### Scenario: destroy removes the log
@e2e exclude a controller contract (LogsController::destroy calling deleteObject on OpenRegister) with no screen of its own; asserted by PHPUnit

- **GIVEN** a log with uuid `<id>` exists
- **WHEN** `destroy('<id>')` is called
- **THEN** `deleteObject('<id>')` is invoked on OR
- **AND** the response is `{ message: 'Log deleted successfully' }`

#### Notes

- ✅ **RESOLVED (integriq#1217, PR #1218).** The IDOR described below was
  real and was confirmed by live exploitation with two non-admin accounts
  before being fixed: a stranger reading another account's log returned
  **HTTP 200** with the payload, and `DELETE` returned **HTTP 200 "Log deleted
  successfully"**, after which the owner's own read returned **404**. All three
  endpoints now answer **403** to a caller the action matrix does not permit,
  and **200** to one it does.
- **Was: HIGH (IDOR / OWASP A01:2021).** All three endpoints were
  `@NoAdminRequired` + `@NoCSRFRequired` and accepted arbitrary log
  UUIDs. Any authed user could list / read / delete every log on the
  instance. `destroy` further enabled audit-trail tampering — users
  could delete logs of their own activity.
- ⚠️ **This note is why the finding is worth reading twice: the defect was
  written down here, at HIGH, and left unpatched.** The original text said *"the
  retrofit documents the surface but does not patch it"*, and nothing chased it,
  because `lib/actions.seed.json` already declared `log.index` / `log.show` /
  `log.destroy` (so the design looked complete) and gate-7 reported **0** for
  this repo throughout (`ConductionNL/.github#365` — it accepts a `401`
  authentication check as an authorisation guard). **A documented,
  correctly-severity-rated vulnerability plus a green security gate is a
  quieter state than an undocumented one.**
- The hardening is the "focused change" this note called for, though not the
  shape it predicted: not admin-only annotations plus per-object scope checks,
  but a call to the action-RBAC guard the app already had and never invoked. A
  synchronization log has no per-user owner to scope to — it is instance-wide
  operational audit data.

---

### Requirement: Synchronization log level statistics and CSV export (REQ-002)

`LogsController::statistics(): JSONResponse` MUST issue five separate
OR `findAll` queries — one per level
(`error` / `warning` / `info` / `success` / `debug`) — under the
`synchronization_log` schema, compose the per-level counts, and return:

```json
{
  "errorCount": N, "warningCount": N, "infoCount": N, "successCount": N, "debugCount": N,
  "levelDistribution": { "error": N, "warning": N, "info": N, "success": N, "debug": N }
}
```

On any `\Exception` the method MUST return `500 { error: 'Could not fetch statistics' }`.

`LogsController::export(?string $level = null, ?string $message =
null, ?string $synchronizationId = null, ?string $dateFrom = null,
?string $dateTo = null): JSONResponse` MUST run the same filter
composition as REQ-001 `index`, query OR WITHOUT pagination, and
build a CSV string in-memory with the header
`UUID,Level,Message,Synchronization ID,User ID,Session ID,Created,Expires`
and one row per log. The response MUST be:

```json
{ "filename": "synchronization_logs_<Y-m-d_H-i-s>.csv", "content": "<csv>", "contentType": "text/csv" }
```

On any `\Exception`: `500 { error: 'Could not export logs' }`.

Both endpoints carry `@NoAdminRequired` + `@NoCSRFRequired` at the route layer,
and MUST delegate the authorization decision to
`ActionAuthService::requireAction()` on `log.statistics` and `log.export`
respectively. That check MUST sit OUTSIDE each method's own
`catch (\Exception)` block: `OCSForbiddenException` is an `\Exception`, so a
guard placed inside would answer `500 { error: 'Could not fetch statistics' }`
/ `500 { error: 'Could not export logs' }` and report a refusal as an outage.

Both routes MUST be registered BEFORE the `logs#show` / `logs#destroy`
`/api/logs/{id}` wildcard. Registered after it, `/api/logs/statistics` and
`/api/logs/export` match as `show(id: 'statistics')` / `show(id: 'export')` and
answer `404 { error: 'Log not found' }` — the body of a real handler, not a
router 404, which is why this was invisible until both endpoints were probed
directly.

#### Scenario: statistics aggregates 5 levels
@e2e exclude a controller contract (LogsController::statistics firing one findAll per level and composing levelDistribution) with no screen of its own; asserted by PHPUnit

- **WHEN** `statistics()` is called
- **THEN** five OR `findAll` queries fire (one per level)
- **AND** the response contains both per-level keys (`errorCount`, etc) and a `levelDistribution` map

#### Scenario: export builds a single CSV string
@e2e exclude an HTTP contract (CSV string with RFC4180 quoting in the GET /api/logs/export JSON body) with no screen of its own; asserted by PHPUnit

- **GIVEN** 3 logs match `level=error`
- **WHEN** `export(level: 'error')` is called
- **THEN** the response `content` is a CSV string with 1 header line + 3 data lines
- **AND** message fields are double-quoted with internal `"` doubled (RFC4180-ish)

#### Notes

- **MEDIUM (soft DoS):** `export` materialises the entire matching
  dataset in PHP memory and returns it in the JSON body. Large
  datasets OOM the worker.
- ✅ **RESOLVED (integriq#1217, PR #1218)** — see the REQ-001 notes. Both
  endpoints now answer **403** to a caller the action matrix does not permit.
- **Was: HIGH (IDOR):** like REQ-001, both endpoints were `@NoAdminRequired`
  — any user could extract every log on the instance via CSV, including the
  `User ID` and `Session ID` columns the header declares.
- ⚠️ **Neither endpoint was reachable at all** before PR #1218's route-ordering
  fix, so the CSV exposure was latent rather than live. That is a correction to
  the severity as originally recorded, not a dismissal of it: the route order
  was one line away from making it live, and nothing in the code expressed the
  dependency.

---

### Requirement: Per-source call log listing and outbound test call (REQ-003)

The system MUST provide per-source call log listing and an outbound test call as follows.
`SourcesController::logs(SearchService $searchService): JSONResponse`
MUST list `call_log` objects from OR with pagination via `_page` /
`_limit`, and apply the call log search parameters as OR property
filters (#2853): `date_from` / `date_to` bound `created` (a bare date as
an upper bound covers that whole day), `status_code` is one code or an
inclusive `low,high` range on `statusCode`, `slow_requests` keeps calls
with `durationMs` over 1000. An empty value sets nothing. `endpoint` and
any value that cannot be read MUST answer 400, never be ignored. Sort
fields are validated against the allow-list `['created', 'status_code',
'endpoint']` before forwarding to OR.

`SourcesController::test(CallService $callService, string $id):
JSONResponse` MUST resolve the source by `$id` (404 on missing) and
then dispatch an outbound HTTP call via `CallService` using the
request body's `query` / `headers` / `method` / `endpoint` / `type` /
`body` fields. The response is the call result (status / headers /
body) as JSON.

Both endpoints carry `@NoAdminRequired` + `@NoCSRFRequired`.

#### Scenario: logs with status_code range
@e2e exclude a controller contract (status_code=400,500 translated to a statusCode gte/lte OpenRegister filter) with no screen of its own; asserted by PHPUnit

- **GIVEN** `?status_code=400,500`
- **WHEN** `logs(...)` is called
- **THEN** OR is queried with `statusCode` `{gte: 400, lte: 500}` inside the call log scope

#### Scenario: an unreadable call log filter answers 400
@e2e exclude an HTTP contract (400 on an unreadable status_code, date_from or endpoint query parameter of the source logs route) with no screen of its own; asserted by PHPUnit

- **GIVEN** `?status_code=4xx`, `?date_from=yesterday-ish` or `?endpoint=/zaken`
- **WHEN** `logs(...)` is called
- **THEN** it answers 400 with the reason and OR is not queried

#### Scenario: test fires a CallService call
@e2e exclude an outbound call to an external system (SourcesController::test dispatching via CallService to the source URL) asserted against a mocked CallService; asserted by PHPUnit

- **GIVEN** a source uuid `src-1` and a body `{ method: 'POST', endpoint: '/foo', body: 'x' }`
- **WHEN** `test($callService, 'src-1')` is called
- **THEN** `CallService` dispatches a POST to the source's resolved URL + `/foo`
- **AND** the response carries the upstream response shape

#### Notes

- **HIGH (SSRF / IDOR):** `test` is `@NoAdminRequired` and accepts
  any source UUID. Even though the URL is admin-configured, source
  UUIDs are guessable and the test action can be used as a blind
  SSRF probe (sources pointing at internal IPs), a credential probe
  (sources with stored auth), or an outbound DoS vector. Triggers
  `hydra-gate-no-admin-idor`.
- **HIGH (info disclosure):** `logs` exposes every source's call
  logs (URLs, status codes, response bodies) to every authed user.

---

### Requirement: App-wide retention settings read and update (REQ-004)

`SettingsService::getSettings(): array` MUST return an array shaped:

```php
[
  'version' => ['appName' => 'Open Connector', 'appVersion' => '0.2.0'],
  'retention' => [
    'successLogRetention'      => <int ms, default 3_600_000>,         // 1h
    'callLogRetention'         => <int ms, default 2_592_000_000>,      // 30d
    'eventMessageRetention'    => <int ms, default 604_800_000>,        // 7d
    'jobLogRetention'          => <int ms, default 2_592_000_000>,      // 30d
    'syncContractLogRetention' => <int ms, default 7_776_000_000>,      // 90d
    'syncLogRetention'         => <int ms, default 2_592_000_000>,      // 30d
  ],
]
```

When the `openconnector / retention` IAppConfig key exists, the method
MUST JSON-decode it and override the per-key defaults via `?? <default>`.

`SettingsService::updateSettings(array $data): array` MUST accept a
shape containing a `retention` key. When present, the method MUST
JSON-encode the retention payload and write it to `openconnector /
retention` via `setValueString`. The method MUST then return
`getSettings()` (the freshly read state).

Both methods throw `\RuntimeException` on `\Exception`, with the
original message wrapped.

#### Scenario: defaults applied when no config
@e2e exclude a pure data rule (SettingsService::getSettings falling back to the 6 default retention values) with no screen of its own; asserted by PHPUnit

- **WHEN** `getSettings()` is called with no `retention` key in IAppConfig
- **THEN** the response carries all 6 default retention values

#### Scenario: update writes JSON and returns freshly read state
@e2e exclude a storage rule (SettingsService::updateSettings writing the retention JSON to IAppConfig and returning getSettings) with no screen of its own; asserted by PHPUnit

- **GIVEN** `data = { retention: { callLogRetention: 86_400_000 } }`
- **WHEN** `updateSettings($data)` is called
- **THEN** `openconnector / retention` is set to a JSON string with the new value
- **AND** the return is `getSettings()` reflecting the updated config

#### Notes

- **LOW (drift):** `appVersion: '0.2.0'` is hard-coded and drifts
  from `appinfo/info.xml`. Documented as observed; fix is to source
  from `IAppManager::getAppVersion`.

---

### Requirement: App-wide stats and DB-vendor-aware retention rebase (REQ-005)

`SettingsService::getStats(): array` MUST return a fixed-shape array
with three sections: `warnings` (counts of records that need
attention — without-expiry / expired across 5 schemas), `totals`
(15 `total<Table>` counts), `sizes` (10 size counters), plus a
`lastUpdated` ISO-8601 timestamp.

Per-table counts MUST be obtained via direct
`SELECT COUNT(*) FROM <table>` queries (one per table). Per-table
`\Exception` failures MUST default the count to `0` and log a `debug`
entry. Any other top-level `\Exception` MUST be wrapped in
`\RuntimeException`.

`SettingsService::rebase(): array` MUST iterate over 6 retention
buckets (success-log, call-log, event-message, job-log, sync-contract-log,
sync-log) and for each non-zero retention value run an SQL `UPDATE`
that sets `expires` on every row where the current value is `NULL` or
empty (and for sync-contract / sync logs also where the value is
`'0000-00-00 00:00:00'` or `created IS NOT NULL`). The
`expires` expression MUST be DB-vendor-portable via
`expiresExpression` (REQ-005 helpers).

Per-bucket exceptions MUST be appended to `results.errors` and logged
via `LoggerInterface::error`. The method MUST always return a result
dict with `startTime`, `endTime`, `duration`, `success`,
`retentionResults`, `errors`.

The two private helpers:

- `expiresExpression(string $createdColumn): string` MUST return a
  parametrised SQL fragment that adds a microsecond interval. The
  expression branches on the active `Doctrine\DBAL\Platforms`
  vendor: PostgreSQL gets
  `<col> + (? || ' microseconds')::interval`; everything else gets
  `DATE_ADD(<col>, INTERVAL ? MICROSECOND)`.
- `columnExists(string $unprefixedTable, string $column): bool` MUST
  return `true` iff the named column exists on the named table. The
  query branches on vendor: PostgreSQL uses
  `information_schema.columns`; others use `SHOW COLUMNS FROM
  \`*PREFIX*<table>\` LIKE <quoted-column>`. Any `\Throwable`
  (e.g. legacy table dropped) MUST return `false`.

`SettingsController::rebase(): JSONResponse` is a thin HTTP wrapper
that calls `SettingsService::rebase()` and returns its result as JSON.
On `\Exception` it returns `500 { error: 'Failed to perform rebase
operation', message: <e->getMessage()> }`. Carries `@NoAdminRequired`
+ `@NoCSRFRequired`.

#### Scenario: getStats aggregates 15 totals
@e2e exclude a server-side computation (SettingsService::getStats issuing one SELECT COUNT(*) per table) with no screen of its own; asserted by PHPUnit

- **WHEN** `getStats()` is called
- **THEN** 15 `SELECT COUNT(*)` queries fire, one per registered table
- **AND** the response carries `totals.totalCallLogs`, `totals.totalJobs`, etc

#### Scenario: rebase on PostgreSQL uses interval syntax
@e2e exclude a DB-vendor SQL rule (PostgreSQL interval syntax in SettingsService::rebase) not observable in a page; asserted by PHPUnit

- **GIVEN** the DB platform is `PostgreSQLPlatform`
- **AND** `retention.callLogRetention = 86_400_000` (1 day in ms)
- **WHEN** `rebase()` is called
- **THEN** the call-logs UPDATE uses `expires = created + (? || ' microseconds')::interval` with `86_400_000_000` (microseconds) as the bound parameter

#### Scenario: rebase on MySQL uses DATE_ADD
@e2e exclude a DB-vendor SQL rule (MySQL DATE_ADD syntax in SettingsService::rebase) not observable in a page; asserted by PHPUnit

- **GIVEN** the DB platform is MySQL (default branch)
- **WHEN** `rebase()` runs the same retention
- **THEN** the UPDATE uses `expires = DATE_ADD(created, INTERVAL ? MICROSECOND)`

#### Scenario: missing legacy table is silently skipped
@e2e exclude a migration rule (rebase skipping the dropped legacy event_messages.expires column via columnExists) with no screen of its own; asserted by PHPUnit

- **GIVEN** the `event_messages.expires` column does NOT exist (legacy table dropped post #820)
- **WHEN** `rebase()` reaches the event-messages bucket
- **THEN** `columnExists` returns `false` (the `\Throwable` catch fires)
- **AND** the result dict contains `retentionResults.eventMessagesUpdated = 'Column expires not found - skipped'`

#### Notes

- **HIGH (privilege escalation / data destruction):** the HTTP
  wrapper `SettingsController::rebase` is `@NoAdminRequired` —
  combined with REQ-004's `updateSettings` (also @NoAdminRequired)
  any authed user can set retention to `1ms` and trigger `rebase`,
  effectively wiping every log on the instance.
- **MEDIUM (bucket clobber):** the first UPDATE branch (success-log
  retention) writes to `*PREFIX*openconnector_call_logs` AND records
  the row count under the key `callLogsUpdated`; the second branch
  (call-log retention) does the same. The second clobbers the first
  in the response dict. Two of the six rebase passes target the
  same table with the same write key — observable bug.
- **MEDIUM (DB portability):** the sources-controller log query
  (REQ-003) uses MySQL-specific `JSON_EXTRACT(response,
  '$.responseTime')` — would fail under Postgres.

### Requirement: The dashboard shows traffic over a chosen period (REQ-SCB-010)

Integriq's start page MUST be a dashboard with a date range. It MUST show lead counts of synchronization runs, dead letters, event deliveries and source circuit breakers by status. It MUST show volume charts over time for the chosen range. The lead counts are a backlog, not a period: they count what is failing or open now, whatever the range, because the counts of a status mean nothing if they forget an old failure.

#### Scenario: an administrator looks at last week
- GIVEN an administrator on the dashboard
- WHEN they set the date range to the last seven days
- THEN the volume charts cover those seven days
- AND the lead counts of failed runs, dead letters, undelivered events and open circuit breakers still count every such record now, whatever the range
- @e2e exclude covered by tests/vitest/dashboardAndHealthPages.spec.js (vitest; the manifest ties the date range and every volume chart's from and to together, and the four lead counts carry no range and filter on a failed or open state, so they count the backlog; the rendered charts are not driven in a browser)

### Requirement: One page shows operational health (REQ-SCB-011)

Integriq MUST offer an operational health page under Reports. It MUST bring together the status of synchronization runs, execution traces, event deliveries and dead letters in one view, so an administrator sees how all integrations are doing without opening each log.

#### Scenario: an administrator checks how things are going
- GIVEN failed runs and pending deliveries in the logs
- WHEN an administrator opens the operational health page
- THEN the page shows the failed runs and the pending deliveries next to the other statuses
- @e2e exclude covered by tests/vitest/dashboardAndHealthPages.spec.js (vitest; the health page groups runs and deliveries by status and charts failed runs; the rendered page is not driven in a browser)

### Requirement: One resolver supplies retention, with the schemas' defaults (REQ-ADEF-001)

Integriq MUST read log retention through one resolver for success logs, call
logs, job logs, synchronization logs, synchronization contract logs, event
messages and execution traces. When no value is configured, the resolver MUST
return the default declared in that schema's `x-openregister-archival` block.
A unit test MUST fail when a resolver default and a schema default differ.

#### Scenario: an unset synchronization log retention is 30 days
@e2e exclude a pure data rule (the retention resolver's 30-day default for synchronization log expires) with no screen of its own; asserted by PHPUnit
- GIVEN an instance with no `retention` app config key
- WHEN a synchronization run writes its log
- THEN the log's `expires` is 30 days after its creation, not 3

#### Scenario: the defaults cannot drift again
@e2e exclude a unit-suite drift test (resolver default vs schema x-openregister-archival default) with no screen of its own; asserted by PHPUnit
- GIVEN a resolver default changed to 14 days for call logs while `call_log` still declares `P30D`
- WHEN the unit suite runs
- THEN the drift test fails naming `call_log`

### Requirement: An administrator sets retention on the admin page (REQ-ADEF-002)

The integriq section of the Nextcloud admin settings MUST show each retention
value in days or hours with its default beside it, and MUST save changes
through an admin-only settings route. A non-administrator MUST NOT be able to
read or change these values. Saved values MUST apply to logs written after the
save.

#### Scenario: an administrator keeps call logs for 90 days
- GIVEN an administrator on the integriq admin settings
- WHEN they set call log retention to 90 days and save
- THEN the page shows 90 days after a reload, and a call made afterwards is logged with an expiry 90 days out
- e2e: tests/e2e/admin-retention-defaults.spec.ts

#### Scenario: a user cannot change retention
@e2e exclude an authorisation rule (403 on the admin-only retention settings route for a non-administrator) with no screen of its own, the e2e rig signs in as admin only; asserted by PHPUnit
- GIVEN a signed-in user who is not an administrator
- WHEN they send an update to the settings route
- THEN the response is 403 and the stored value is unchanged

### Requirement: Changed retention can be applied to existing logs (REQ-ADEF-003)

The admin page MUST offer "Apply to existing logs", which MUST queue a
background job that recomputes `expires` from `created` for the existing log
objects of each changed kind, in bounded pages, and MUST show its progress.
Integriq MUST NOT update the legacy `openconnector_*` tables for this.

#### Scenario: existing call logs follow the new value
- GIVEN 10,000 call logs created under a 30-day retention and a new value of 90 days
- WHEN the administrator chooses "Apply to existing logs"
- THEN a job is queued, the page shows its progress, and afterwards each call log's `expires` is 90 days after its creation
- @e2e exclude a background job over many objects; covered by PHPUnit on RetentionRebaseJob and a Playwright check that the button queues it
