---
status: done
---

# job-scheduling Specification

## Purpose
Schedules, runs, and logs Integriq background jobs. It registers jobs as Nextcloud timed tasks, sweeps and executes due jobs on a cron cadence (honouring enablement, next-run time, single-run, and force-run semantics), exposes manual run/test endpoints and a paginated job-log API, and periodically deletes expired call, job, and synchronization logs according to per-job and global retention.


## Requirements

### Requirement: Job log listing with pagination and filter parameters (REQ-001)

`JobsController::logs(SearchService $searchService): JSONResponse` MUST
return job-log records from OR (`register: 'integriq', schema:
'job_log'`) under `@NoAdminRequired` / `@NoCSRFRequired`.

The endpoint MUST accept pagination via `_page` (default 1) and `_limit`
(default 20) query parameters, compute `offset = (page - 1) * limit`, and
strip them plus any other `_`-prefixed special params before passing to OR.

The response shape MUST be:

```json
{ "results": [<jobLogs>], "page": N, "pages": N, "results_count": N, "total": N }
```

On any `\Exception`, the method MUST return `500` with body
`{ "error": "Failed to retrieve logs: <message>" }` (using the localised
string).

#### Scenario: pagination computes page and offset from query params
@e2e exclude an HTTP contract (_page/_limit to limit/offset and page in the GET /api/jobs/logs body) with no screen of its own; asserted by PHPUnit

- **GIVEN** `?_page=3&_limit=5`
- **WHEN** `logs(...)` is called
- **THEN** OR is queried with `limit=5, offset=10`
- **AND** the response carries `page=3`

#### Scenario: exception path returns 500 with localised error
@e2e exclude an HTTP contract (500 with localised error body from GET /api/jobs/logs when OpenRegister throws) with no screen of its own; asserted by PHPUnit

- **GIVEN** OR throws `\Exception('db down')`
- **WHEN** `logs(...)` is called
- **THEN** the response status is 500
- **AND** the body is `{ "error": "Failed to retrieve logs: db down" }`

#### Notes

- **MEDIUM (info disclosure):** `@NoAdminRequired` lets every authed user
  list every job's logs — there is no `userId` filter. Job logs carry
  stack traces and result messages that can leak service internals.
- **MEDIUM (silently broken filter):** the docstring promises `date_from`,
  `date_to`, `status`, `slow_executions` filtering. The code builds
  `$searchConditions` / `$searchParams` arrays for these but never passes
  them to the OR query — the filters are dead. Pinning this as the
  observed behaviour so a follow-up fix is intentional, not a "did we
  break something?" surprise.

---

### Requirement: Manual job execution endpoints with forceRun semantics (REQ-002)

`JobsController::run(string $id): JSONResponse` MUST resolve the OR
`job` object for `$id` (returning `404` with `{ error: 'Job not found' }`
on `DoesNotExistException`), then call `JobService::executeJob(job: $job,
forceRun: <parsed>)`. The `forceRun` flag MUST be parsed from the request
body's `forceRun` field via `FILTER_VALIDATE_BOOLEAN`; absent → `false`.

`JobsController::test(string $id): JSONResponse` MUST follow the same
shape but ALWAYS pass `forceRun: true`.

Both methods MUST return the executed `job_log` as a JSON-serialised
object, or `null` (the literal JSON `null`) if `executeJob` returned
`null` (job not yet due and no force). On any other `Exception`, the
response is `500` with body `{ "error": "Failed to execute job: <message>" }`.

Both methods carry `@NoAdminRequired` and `@NoCSRFRequired`.

#### Scenario: run defaults to non-force execution
@e2e exclude an HTTP contract (POST /api/jobs/run/{id} passes forceRun false to JobService::executeJob and returns literal null) with no screen of its own; the run modal's rendering of it is covered by app-shell-and-logs-ui; asserted by PHPUnit

- **GIVEN** a job that is not yet due and no `forceRun` in the body
- **WHEN** `run('<uuid>')` is called
- **THEN** `JobService::executeJob` is invoked with `forceRun: false`
- **AND** the response body is literal `null`

#### Scenario: test always forces
@e2e exclude an HTTP contract (POST /api/jobs/test/{id} always passes forceRun true to JobService::executeJob) with no screen of its own; asserted by PHPUnit

- **GIVEN** a disabled job
- **WHEN** `test('<uuid>')` is called
- **THEN** `JobService::executeJob` is invoked with `forceRun: true`
- **AND** the job runs anyway

#### Scenario: missing job returns 404
@e2e exclude an HTTP contract (404 with Job not found from POST /api/jobs/run/{id} for an unknown id) with no screen of its own; asserted by PHPUnit

- **WHEN** `run('does-not-exist')` is called
- **THEN** the response status is 404
- **AND** the body is `{ "error": "Job not found" }`

#### Notes

- **UI surface:** both endpoints are invoked from the Jobs index row actions
  through the shared run/test modal (`app-shell-and-logs-ui` REQ-SHELLUI-004),
  which exposes `forceRun` and renders the returned `job_log`. Because
  `test()` is `run()` with `forceRun` forced on — the engine has no dry-run
  mode for jobs — the `test` row action is labelled "Force run (ignore
  schedule)". It read "Test (dry run)" until that modal made the claim visible
  enough to be worth correcting. The `null`-body case above is likewise
  reported as "nothing was executed" rather than as a successful trigger.
- **HIGH (IDOR / ADR-005 Rule 3 / OWASP A01:2021):** both endpoints are
  `@NoAdminRequired` / `@NoCSRFRequired` and accept arbitrary job UUIDs
  with no per-object authorization guard. Any authenticated user can
  trigger arbitrary background jobs — including jobs configured with a
  privileged `userId` (see REQ-004 session-clobber note for the
  privilege-escalation chain). This triggers `hydra-gate-no-admin-idor`.
- The retrofit deliberately documents this attack surface but does not
  silently add a guard — that lands as a focused security change with
  test coverage and an admin-config decision (per-job ACL? admin-only?
  same as OR's object permissions?).

---

### Requirement: Background job dispatch via NC TimedJob (REQ-003)

`JobTask::run(mixed $argument): void` (extends `NC TimedJob`) MUST
delegate execution to `JobService::run()` and MUST NOT inspect the
`$argument` parameter. The task is registered with:

- `setInterval(300)` — 5-minute cadence
- `setTimeSensitivity(IJob::TIME_SENSITIVE)` — honour the cron schedule
- `setAllowParallelRuns(false)` — at most one instance at a time

#### Scenario: every cron invocation calls JobService::run unconditionally
@e2e exclude a background job (JobTask::run delegating to JobService::run regardless of its argument) with no screen of its own; asserted by PHPUnit

- **GIVEN** a JobTask instance scheduled with arguments `{ jobId: 'abc', forceRun: true }`
- **WHEN** NC's cron invokes `JobTask::run($argument)`
- **THEN** the method calls `JobService::run()` with no arguments
- **AND** the `jobId` in `$argument` is NOT used to scope execution

#### Notes

- **MEDIUM (correctness / performance drift):** the method ignores
  `$argument` and always sweeps all due jobs. This makes
  `IJobList::scheduleAfter(...args)` calls (REQ-004 §scheduleJob)
  effectively no-ops for per-job targeting — every cron tick processes
  every due job, regardless of which one was queued. Net: O(N) queue
  becomes O(N²) execution as more jobs are scheduled. Documented as
  observed; tightening to honour `$argument['jobId']` is a separate
  change.

---

### Requirement: Job scheduling registration and execution with retention-bounded logs (REQ-004)

`JobService::scheduleJob(ObjectEntity $job): ObjectEntity` MUST inspect
the job's `isEnabled` flag and existing `jobListId`. If `isEnabled ===
false` OR `jobListId !== null`, the method MUST clear `jobListId` to
`null`, save the job via `objectService->saveObject`, and return. (See
Notes on the disable bug below.)

Otherwise the method MUST add a new `JobTask` entry to `IJobList` —
either via `scheduleAfter` (when `scheduleAfter` field is set) or
`add(...)` — using `arguments = $jobData['arguments'] ++ ['jobId' =>
$job->getUuid()]`. It then MUST resolve the new entry's id via
`getJobListId(JobTask::class)`, write it back as `jobListId`, save, and
return the saved entity.

`JobService::executeJob(ObjectEntity $job, bool $forceRun = false):
?ObjectEntity` MUST:

1. Short-circuit (return a WARNING log) if `isEnabled === false` and
   `!$forceRun`.
2. Short-circuit (return `null`, no log) if `nextRun` is in the future
   and `!$forceRun`.
3. If `userId` is set on the job, capture the prior session user
   (`userSession->getUser()`) before overriding it, then set the session
   user to the job's configured `userId`. If the configured `userId` does
   not resolve to an existing user, skip the job with a WARNING log and
   do not touch the session. The action's execution (step 4) MUST be
   wrapped so that, in a `finally` block, the prior session user is always
   restored — regardless of whether the action succeeded or threw —
   before `executeJob` returns or continues to log-writing (#1006: without
   restoration, the first user-scoped job's identity would stick for every
   subsequent job processed by the same PHP worker/process, including
   jobs run later in the same cron pass or a subsequent HTTP-triggered
   `run`/`test` call).
4. Resolve `jobClass` from the DI container and invoke `->run($arguments)`,
   catching any `\Throwable` so a thrown exception from the job's action
   does not prevent step 3's session restoration or step 10's job-log
   write; the caught exception is recorded as an ERROR job log entry
   (existing H3 behavior).
5. Compute execution time in milliseconds.
6. If `isSingleRun` and `!$forceRun`, set `isEnabled = false`.
7. Update `lastRun = now()`; compute `nextRun = now + interval seconds`
   (whether or not the action threw — a thrown exception still advances
   the schedule by the job's interval so a persistently-failing job does
   not permanently block itself as "due"), honouring a rate-limit override
   in `$result['nextRun']` (Unix timestamp) on success, rounding to the
   next minute when the seconds component is non-zero. Set the time to
   top-of-minute.
8. Save the job back to OR.
9. Compute the success / error retention via `calculateExpires` (max of
   per-job + global retention, `null` if either is `0`).
10. Compose `logData` (level/message/executionTime/expires/stackTrace)
    from the action's result and save via `saveJobLog`.

`JobService::run(): array` MUST query OR for `register=openconnector,
schema=job, isEnabled=true`, filter out jobs whose `nextRun` is in the
future, and call `executeJob` on each, collecting non-null logs into
the return array. Because `executeJob` already catches action-level
`\Throwable`s internally (step 4 above) and always writes a job log,
`run()`'s own `try/catch (\Throwable)` around each `executeJob` call
exists as a second line of defense against **infrastructure-level**
failures (e.g. `saveObject`/`saveJobLog` DB errors) that `executeJob`
itself cannot recover from: on such a throw, `run()` MUST skip that job
(the exception is swallowed, not rethrown) and continue to the next due
job in the same pass (#1005: a single job's failure — at either the
action level or the infrastructure level — MUST NOT prevent the
remaining due jobs in the same cron sweep from running).

`JobService::getJobListId(IJob|string $job): ?int` MUST query the
`oc_jobs` table for the most recent row matching the given class
(`ORDER BY id DESC LIMIT 1`) and return the id, or `null` if no match.

`JobService::saveJobLog(...)` (private) MUST compose the log object
(jobId, jobClass, jobListId, arguments, lastRun, nextRun, created) ++
`$logData`, default `expires` based on log level (`INFO`: +1h, `WARNING`
/ `ERROR`: +3d, default: +30d) if not set, and save to OR.

`JobService::truncateMessage(string $message, int $maxLength = 10000):
string` MUST return `$message` unchanged if it fits, otherwise truncate
to `maxLength - 50` chars + the marker `'... [Message truncated -
original length: <N> characters]'`.

`JobService::calculateExpires(...int $retentions): ?DateTime` MUST
return `null` if any retention is `0` (indefinite retention), otherwise
return `new DateTime('now +' . max($retentions) . 'milliseconds')`.

<!-- Previous behavior: step 3 set the session user via setUser($user)
     and never restored the prior session user (the "session-clobber"
     bug, #1006) — this text now documents the fix already present in
     HEAD (JobService::executeJob()'s try/finally around action
     execution). run()'s per-job try/catch (#1005) was also
     undocumented in the prior spec text; it is now described above. No
     code change is introduced by this delta — it corrects spec text
     that had fallen out of sync with already-shipped fixes. -->

#### Scenario: scheduleJob registers a new JobTask entry
@e2e exclude a PHP service call (JobService::scheduleJob adding a JobTask to IJobList and saving jobListId) with no screen of its own; asserted by PHPUnit

- **GIVEN** a job with `isEnabled: true`, `jobListId: null`, no `scheduleAfter`
- **WHEN** `scheduleJob($job)` is called
- **THEN** `IJobList::add(JobTask::class, arguments + {jobId: <uuid>})` is invoked
- **AND** the saved job has the new `jobListId` populated

#### Scenario: executeJob honours nextRun unless forced
@e2e exclude a PHP service call (JobService::executeJob returning null for a job whose nextRun is in the future) with no screen of its own; asserted by PHPUnit

- **GIVEN** a job with `nextRun = now + 1 hour`, `isEnabled: true`
- **WHEN** `executeJob($job, forceRun: false)` is called
- **THEN** the method returns `null` (no log)
- **AND** the job action is NOT invoked

#### Scenario: forceRun bypasses both isEnabled and nextRun
@e2e exclude a PHP service call (JobService::executeJob with forceRun ignoring isEnabled and nextRun) with no screen of its own; asserted by PHPUnit

- **GIVEN** a job with `isEnabled: false`, `nextRun: now + 1h`
- **WHEN** `executeJob($job, forceRun: true)` is called
- **THEN** the action is invoked
- **AND** a SUCCESS / matching-level log is saved

#### Scenario: rate-limit nextRun is honoured if later than the interval-based one
@e2e exclude a server-side computation (JobService picking the later of the action's rate-limit nextRun and the interval) with no screen of its own; asserted by PHPUnit

- **GIVEN** action returns `{ nextRun: <unix-timestamp 30 min from now>, level: 'SUCCESS' }`
- **AND** the job's interval would have produced nextRun 10 min from now
- **WHEN** `executeJob` runs
- **THEN** the saved `nextRun` is the rate-limit timestamp (rounded to next minute)

#### Scenario: truncateMessage truncates with marker
@e2e exclude a PHP service call (JobService::truncateMessage length and marker) with no screen of its own; asserted by PHPUnit

- **GIVEN** a message of 50_000 characters
- **WHEN** `truncateMessage($msg, 10000)` is called
- **THEN** the return is 9_950 chars of original + the truncation marker
- **AND** the marker reports original length 50000

#### Scenario: calculateExpires returns null on indefinite
@e2e exclude a PHP service call (JobService::calculateExpires returning null for a zero retention) with no screen of its own; asserted by PHPUnit

- **WHEN** `calculateExpires(3600000, 0)` is called
- **THEN** the result is `null`

#### Scenario: a throwing job's identity does not bleed into the next job (#1006)
@e2e exclude a background job (session user restored after a throwing job in the JobService::run cron sweep, #1006) with no screen of its own; asserted by PHPUnit

- **GIVEN** two enabled jobs due in the same `run()` pass — job A configured
  with `userId: 'alice'` whose action throws, and job B with no `userId`
  configured
- **WHEN** `run()` processes job A followed by job B in the same pass
- **THEN** the session user during job A's action execution SHALL be
  `alice`
- **AND** the session user during job B's execution (and after `run()`
  returns) SHALL be the same as the session user in effect before job A ran
  (NOT `alice`)

#### Scenario: a throwing job does not block the rest of the cron sweep (#1005)
@e2e exclude a background job (a throwing job not halting the JobService::run cron sweep, #1005) with no screen of its own; asserted by PHPUnit

- **GIVEN** three enabled, due jobs — job A (throws), job B, job C — in the
  same `run()` pass
- **WHEN** `run()` executes
- **THEN** job B and job C SHALL both execute and produce job logs
- **AND** job A's `nextRun` SHALL be advanced by its configured interval
  (not left unchanged / immediately due again)
- **AND** the returned array SHALL contain job logs for A (ERROR), B, and C

#### Notes

- **HIGH (disable doesn't actually disable):** `scheduleJob`'s disable
  path clears the integriq-side `jobListId` but leaves the
  underlying NC `oc_jobs` row in place (the commented-out
  `removeById` call). The next `JobTask::run` sweep walks OR for
  `isEnabled = true`, so the disabled job will be skipped — but a
  separate `JobTask` row also persists, which could re-run on its own
  cron schedule if its arguments happen to contain a stale `jobId`.
  Documented as observed; the fix is to switch to a public NC API or
  upstream a `IJobList::removeById` method. Unchanged by this delta —
  out of scope.
- **RESOLVED (was "HIGH session-clobber"):** the prior spec text
  documented `executeJob` calling `$userSession->setUser($user)` and
  never resetting it, creating a privilege-escalation chain when
  combined with REQ-002's IDOR (any authed user triggering a job that
  then runs as an admin identity for the rest of the request). Verified
  against HEAD: `executeJob` now captures the prior session user and
  restores it in a `finally` block (#1006) regardless of success or
  failure, closing that escalation chain. REQ-002's underlying IDOR
  (missing per-object authorization on `run`/`test`) is a separate,
  still-open finding — unchanged by this delta.
- **LOW (unit hazard):** per-job `logRetention` is in seconds; service
  internals are in milliseconds — the `* 1000` happens at every save.
  Consistent here but easy to misuse downstream.
- **LOW (NC API gap):** `getJobListId` is best-effort `ORDER BY id DESC
  LIMIT 1` because NC's `IJobList` does not surface a way to read the
  id of a just-added job. Documented for visibility.

### Requirement: Periodic expired-log cleanup across log schemas (REQ-005)

`LogCleanUpTask::run(mixed $argument): void` MUST delete expired objects
from each of these OR schemas, in order: `call_log`, `job_log`,
`synchronization_contract_log`, `synchronization_log`.

`LogCleanUpTask::cleanupSchema(string $schema): void` (private) MUST
query OR with `register=openconnector, schema=$schema, expires[lt] = now`
and call `deleteObject($object->getUuid())` for each result. Per-object
delete failures MUST be silently swallowed (`catch (\Exception) {}`) so
that one bad row does not abort the sweep.

The task is registered with:

- `setInterval(60)` — every minute (with a `@todo change to hour` comment)
- `setTimeSensitivity(IJob::TIME_INSENSITIVE)`
- `setAllowParallelRuns(true)` — concurrent sweeps allowed

#### Scenario: each schema is cleaned in order
@e2e exclude a background job (LogCleanUpTask::run stripping expired bodies and then cleaning the log schemas in order) with no screen of its own; covered by `tests/Unit/BackgroundJob/LogCleanUpTaskTest.php::testRunStripsBodiesAndStillDeletesExpiredLogs` (phpunit)

- **WHEN** `run()` is invoked
- **THEN** the bodies of call records past `bodyExpiresAt` are stripped first
- **AND** then `cleanupSchema` runs for `call_log`, `stuf_message` (only rows still `retrying`), `job_log`, `synchronization_contract_log` and `synchronization_log`, in that order

#### Scenario: cleanupSchema soft-fails per object
@e2e exclude a background job (LogCleanUpTask::cleanupSchema continuing past a refused deletion) with no screen of its own; covered by `tests/Unit/BackgroundJob/LogCleanUpTaskTest.php::testARefusedDeletionIsLoggedAndTheSweepContinues` (phpunit)

- **GIVEN** OR returns expired objects and `deleteObject` throws on one of them
- **WHEN** `cleanupSchema('call_log')` runs
- **THEN** the other objects are still deleted
- **AND** one warning is logged that names the schema and the uuid of the record that could not be deleted

#### Notes

- **MEDIUM (cron-storm):** `setInterval(60)` + `setAllowParallelRuns(true)`
  means concurrent sweeps stack on a busy instance with slow OR queries.
  The `@todo change to hour` comment indicates the author knew this.
- **MEDIUM (retried every minute):** a persistent malformed log object
  that cannot be deleted is retried on every sweep. It is no longer
  silent: each refusal is logged as a warning with the schema and uuid.
  Documented as observed.

### Requirement: Abandoned synchronization runs are swept to a terminal state (REQ-006)

A `synchronization_run` record is opened with `status: running` by
`SynchronizationRunProgressService::start()` and closed by its `finish()`. If the
process dies in between — a killed worker, a PHP fatal, a request timeout, a
container restart — nothing closes it and the record reads `running` for ever. A
permanently-`running` row is indistinguishable from a genuinely live one, so the
UI built to answer *"is my sync still going?"* answers it wrongly.

`StaleRunSweepJob` (registered in `appinfo/info.xml` as
`OCA\Integriq\BackgroundJob\StaleRunSweepJob`) MUST close such records.

**Trigger.** An `OCP\BackgroundJob\TimedJob` with `setInterval(seconds: 300)` —
every five minutes. It sets neither `setTimeSensitivity()` nor
`setAllowParallelRuns()`, so Nextcloud's defaults apply (unlike REQ-005's
`LogCleanUpTask`, which sets both).

**Selection.** `run()` MUST query OR with
`findAll(config: ['filters' => ['register' => 'integriq', 'schema' =>
'synchronization_run', 'status' => 'running']], _rbac: false, _multitenancy:
false)` and read `$result['results'] ?? $result`. Because the filter names
`status: running`, records already in a terminal state (`success` or `failed`)
are never selected and are never modified — including records this job itself
closed on an earlier tick, which makes the sweep idempotent. The read runs with
RBAC and multi-tenancy disabled, so it sweeps across all tenants.

**What counts as stale.** The discriminator is **write recency, not status**. For
each selected record the job resolves a "last progress" timestamp in this order:

1. `updatedAt` from the object body, else `startedAt` from the object body
   (null-coalescing: the first key that is *present*, not the first that parses);
2. if that value is absent or does not parse, the entity's own `getCreated()`;
3. if neither parses, the record is **left alone** and a warning is logged.

`toTimestamp()` accepts a `DateTimeInterface` (via `getTimestamp()`), an `int`
verbatim, or a non-empty string via `strtotime()`; anything else yields `null`.

A record is stale when `time() - lastProgress >= StaleRunSweepJob::STALE_AFTER_SECONDS`,
a public constant of **1800** (30 minutes).

**Transition applied.** For a stale record the job MUST set, on the object body:

- `status` to `failed`
- `finishedAt` to the current time as ISO-8601 (`(new DateTime())->format('c')`)
- `message` to a fixed string naming the threshold in minutes and stating that
  the record was closed by `StaleRunSweepJob` and **not** by the run itself, so
  its counters are the last ones observed rather than a final tally.

The counter properties (`found`, `processed`, `created`, `updated`, `deleted`,
`invalid`, `currentPage`, `filesPending`, …) are **not** recomputed or reset —
they keep their last-observed values, which is what the `message` warns about.

The write MUST be
`saveObject(object: …, register: 'integriq', schema: 'synchronization_run',
uuid: $entity->getUuid(), _rbac: false, _multitenancy: false, silent: true,
_validation: false)`.

**Failure handling.**

- A failure of the *initial query* is caught, logged at `warning`, and the whole
  tick returns — no record is examined.
- A failure of an *individual* `saveObject` is caught, logged at `warning` naming
  the run uuid, and the loop continues with the next record.
- A record with no usable timestamp is logged at `warning` and skipped.

**Logging.** An `info` line naming the count is emitted **only when at least one
record was closed**. A sweep that closes nothing logs nothing.

#### Scenario: an abandoned run is closed as failed
@e2e exclude covered by `tests/Unit/BackgroundJob/StaleRunSweepJobTest.php::testAStaleRunIsClosedAsFailed` (phpunit); StaleRunSweepJob closing a running synchronization_run idle 30+ minutes as failed; a background job with no screen of its own

- **GIVEN** a `synchronization_run` with `status: running` whose `updatedAt` is
  45 minutes old
- **WHEN** `run()` is invoked
- **THEN** `saveObject` is called for that uuid with `status: failed`
- **AND** `finishedAt` is set to the current time in ISO-8601
- **AND** `message` states the record was closed by the sweep, not by the run
- **AND** an `info` line reports `closed 1 abandoned synchronization run(s).`

#### Scenario: a recently-updated run is left alone
@e2e exclude covered by `tests/Unit/BackgroundJob/StaleRunSweepJobTest.php::testARecentRunIsNotClosed` (phpunit); StaleRunSweepJob leaving a recently-updated running record alone; a background job with no screen of its own

- **GIVEN** a `running` record whose `updatedAt` is 60 seconds old
- **WHEN** `run()` is invoked
- **THEN** `saveObject` is NOT called for it
- **AND** nothing is logged

#### Scenario: a run killed before its first progress tick falls back
@e2e exclude a background job (StaleRunSweepJob falling back to startedAt when updatedAt is absent) with no screen of its own; asserted by PHPUnit

- **GIVEN** a `running` record with no `updatedAt`, a `startedAt` 40 minutes old
- **WHEN** `run()` is invoked
- **THEN** `startedAt` is used as the last-progress timestamp
- **AND** the record is closed as `failed`

#### Scenario: a record whose age cannot be established is not closed
@e2e exclude covered by `tests/Unit/BackgroundJob/StaleRunSweepJobTest.php::testARunWithNoUsableTimestampIsNotClosed` (phpunit); StaleRunSweepJob skipping a record with no parseable timestamp; a background job with no screen of its own

- **GIVEN** a `running` record with no parseable `updatedAt`, `startedAt` or
  `created`
- **WHEN** `run()` is invoked
- **THEN** `saveObject` is NOT called for it
- **AND** a `warning` names the uuid and says it is not being closed

#### Scenario: one unwritable record does not abort the sweep
@e2e exclude a background job (StaleRunSweepJob continuing past a failing saveObject) with no screen of its own; asserted by PHPUnit

- **GIVEN** three stale records and `saveObject` throws on the second
- **WHEN** `run()` is invoked
- **THEN** `saveObject` is attempted for all three
- **AND** a `warning` names the failing uuid
- **AND** the `info` line reports `closed 2`

#### Scenario: a failed query aborts the tick without touching anything
@e2e exclude covered by `tests/Unit/BackgroundJob/StaleRunSweepJobTest.php::testAReadFailureIsSwallowedAndLogged` (phpunit); StaleRunSweepJob returning when its findAll query throws; a background job with no screen of its own

- **GIVEN** `findAll` throws
- **WHEN** `run()` is invoked
- **THEN** a `warning` is logged and `run()` returns
- **AND** `saveObject` is never called

#### Scenario: terminal runs are never re-opened or re-closed
@e2e exclude a background job (StaleRunSweepJob never selecting success or failed runs) with no screen of its own; asserted by PHPUnit

- **GIVEN** records with `status: success` and `status: failed`
- **WHEN** `run()` is invoked
- **THEN** neither is selected by the query and neither is modified

#### Notes

- ⚠️ **MEDIUM (liveness is inferred from write recency, not from the process).**
  The class docblock states that a merely slow run "is never mistaken for a dead
  one" because the threshold is a large multiple of
  `SynchronizationRunProgressService::THROTTLE_SECONDS` (2.0). That holds only
  while the engine keeps *calling* `tick()`. `tick()` is caller-driven and its
  throttle is a **ceiling on write frequency, not a floor on refresh** — it
  returns early when less than 2 seconds have elapsed, but nothing refreshes
  `updatedAt` when no call is made. A run blocked inside a single long unit of
  work — one enormous object, a hung upstream HTTP call — therefore stops
  advancing `updatedAt` and **will be closed as `failed` after 30 minutes while
  its process is still alive**, after which the still-running process may
  continue writing to a record now marked terminal. Documented as observed; the
  code detects write recency, not liveness.
- **LOW (a malformed `updatedAt` skips `startedAt`).** The fallback chain uses
  `??`, which tests presence, not parseability. A record whose `updatedAt` is
  present but empty or unparseable makes `$last` non-null, so `startedAt` is
  never consulted and the job falls straight through to the entity's `created`.
  Harmless in practice (`created` precedes `startedAt`, so the record is aged
  slightly *more* and swept no later), but it is not the order the fallback
  comment describes.
- **LOW (the closing write bypasses validation and events).** `_validation: false`
  means the written `status` is not checked against the schema's
  `enum: [running, success, failed]` — it happens to be a member — and
  `silent: true` suppresses the update event, so anything watching
  `synchronization_run` for changes does not observe the sweep. Both are
  deliberate for a system job; recorded so neither reads as an oversight.
- **LOW (a zero-close sweep is invisible).** Nothing is logged when the job runs
  and finds nothing stale, so "swept, nothing to do" and "did not run" are
  indistinguishable in the log.
- `STALE_AFTER_SECONDS` is `public`, so a test may assert against it rather than
  hard-coding 1800.

### Requirement: Work deferred off a request runs on the cron worker with its dispatch-time context (REQ-007)

Work that an event listener triggers but that cannot change the outcome of the
request it observes SHALL be deferred to a background job rather than run inside
that request (ADR-078). The extended-view cascade is the reference case: a
deleted `view` used to run one unbounded `findAll()` plus one `delete()` per
matching row before the delete response was written.

A deferred job of this kind SHALL:

- Be a **one-shot** `QueuedJob`, so it removes itself once run and can never
  re-queue itself and starve the cron queue behind it.
- Carry everything it needs in the dispatched entry — register id, schema id and
  identifier captured at dispatch time. It SHALL NOT re-resolve the subject
  through the deferred-entry object resolver: that resolver returns null for a
  soft-deleted object by design, so a delete cascade re-resolved that way would
  find nothing and report success — a flawless no-op.
- Bound its work per entry (`CASCADE_LIMIT`, 500 rows) rather than deleting an
  unbounded result set.
- Run as the dispatching user, re-established from the captured context.
- State the reason when it cannot proceed rather than inventing a fallback.

@e2e exclude backend deferred-job dispatch and cron execution internals — covered by PHPUnit, not browser UI

#### Scenario: the delete request returns without waiting for the cascade
@e2e exclude a timing property (the view delete response not waiting for the queued extendview cascade job) not observable in a page; asserted by PHPUnit

- **GIVEN** a `view` object with matching `extendview` objects
- **WHEN** the view is deleted
- **THEN** the delete response is written as soon as the view itself is gone
- **AND** a deferred cascade job is queued to remove the extended views

#### Scenario: the deferred job uses captured ids, not a re-resolution
@e2e exclude a background job (the queued extendview cascade using dispatch-time register, schema and identifier) with no screen of its own; asserted by PHPUnit

- **GIVEN** a queued cascade entry for a view that is now soft-deleted
- **WHEN** the job runs
- **THEN** it locates the extended views from the register id, schema id and
  identifier captured at dispatch time
- **AND** it does not report success having found nothing, which is what
  re-resolving the soft-deleted subject would have produced

#### Scenario: OpenRegister unavailable between dispatch and run is reported, not faked
@e2e exclude a background job (the extendview cascade logging the reason when OpenRegister is unavailable) with no screen of its own; asserted by PHPUnit

- **GIVEN** a queued cascade entry
- **WHEN** the job runs and the OpenRegister object service is unavailable
- **THEN** the entries are dropped
- **AND** the reason is recorded in the log rather than the job reporting a
  successful cascade

### Requirement: A job can carry a calendar schedule instead of an interval (REQ-JCAL-001)

The `job` schema MUST accept a `schedule` object whose `type` is `interval` or
`calendar`. A calendar MUST carry weekdays, an optional day-of-month rule
(`first`, `last`, `firstWorkingDay`, `lastWorkingDay` or a day number from 1
to 31), one or more times of day, an IANA time zone and an optional list of
dates to skip. A job without `schedule` MUST behave as `type: interval`.

#### Scenario: a pull runs at seven on working days
@e2e tests/e2e/job-calendar-schedule.spec.ts
- GIVEN an administrator on the Jobs page editing a synchronization job
- WHEN they choose "On a calendar", tick Monday to Friday, set 07:00 and time zone Europe/Amsterdam, and save
- THEN the job's next run is the next weekday at 07:00 Amsterdam time
- e2e: tests/e2e/job-calendar-schedule.spec.ts

#### Scenario: an existing interval job is unchanged
@e2e exclude a background job (a job with interval 3600 and no schedule getting nextRun one hour later on the cron loop) with no screen of its own; covered by `tests/Unit/Service/JobServiceCalendarTest.php::testAnIntervalJobWithoutAScheduleIsUnchanged` (phpunit)
- GIVEN a job saved before this change with `interval` 3600 and no `schedule`
- WHEN it runs
- THEN its next run is one hour later, as before

### Requirement: The next run follows the calendar after success and after failure (REQ-JCAL-002)

After a calendar job runs, `JobService` MUST set `nextRun` to the first
calendar slot after the current time, whether the run succeeded or failed. A
calendar job with no `nextRun`, or whose schedule changed since `nextRun` was
computed, MUST get its next run computed and MUST NOT run on that tick.

#### Scenario: the last working day of the month
@e2e exclude a pure computation (the calendar calculator resolving lastWorkingDay to Friday 30 October 2026) with no screen of its own; covered by `tests/Unit/Service/JobCalendarScheduleTest.php::testLastWorkingDayOfTheMonth` (phpunit)
- GIVEN a job with `dayOfMonth: lastWorkingDay` at 18:00 and 31 October 2026 falling on a Saturday
- WHEN the calculator computes the next run from 1 October 2026
- THEN the result is Friday 30 October 2026 at 18:00

#### Scenario: a skipped date is skipped
@e2e exclude a pure computation (the calendar calculator skipping a date in the skipped-dates list) with no screen of its own; covered by `tests/Unit/Service/JobCalendarScheduleTest.php::testASkippedDateIsSkipped` (phpunit)
- GIVEN a working-day job at 07:00 with 25 December 2026 in its skipped dates
- WHEN the calculator computes the next run from 24 December 2026 at 08:00
- THEN the result is Monday 28 December 2026 at 07:00

#### Scenario: a failure waits for the next slot
@e2e exclude a background job (JobService advancing a failed calendar job to its next slot) with no screen of its own; covered by `tests/Unit/Service/JobServiceCalendarTest.php::testAFailedCalendarRunWaitsForTheNextSlot` (phpunit)
- GIVEN a calendar job at 07:00 on working days whose run fails on Tuesday
- WHEN `JobService` advances the timeline
- THEN the next run is Wednesday at 07:00, not the next tick

#### Scenario: an edited calendar is picked up
- GIVEN a calendar job whose next run is Monday at 07:00
- WHEN an administrator changes its time to 09:00
- THEN on the next tick the next run becomes Monday at 09:00 and the job does not run early
- @e2e exclude a cron tick; covered by `tests/Unit/Service/JobServiceCalendarTest.php::testAnEditedCalendarIsRescheduledNotRun` (phpunit) on JobService::run

### Requirement: The job form previews the next five run times (REQ-JCAL-003)

The job form MUST show the next five run times of a calendar as the
administrator edits it, computed by the same calculator the run loop uses,
through `POST /api/jobs/schedule-preview`. The route MUST require the action
`job.schedule-preview`.

#### Scenario: the preview answers "which days"
@e2e tests/e2e/job-calendar-schedule.spec.ts
- GIVEN an administrator editing a calendar with `dayOfMonth: first` at 06:00
- WHEN they change the rule to `firstWorkingDay`
- THEN the preview lists the next five first working days at 06:00
- e2e: tests/e2e/job-calendar-schedule.spec.ts

### Requirement: A calendar job migrates to a flow only when a cron can say it (REQ-JCAL-004)

The job to flow generator MUST translate a calendar with weekdays and whole
times, and no day-of-month rule and no skipped dates, into a five-field cron
per time of day. It MUST refuse any other calendar with a reason that names the
field a cron cannot express, and MUST NOT round or drop it.

#### Scenario: a weekday calendar becomes a cron
@e2e exclude an OCC command (integriq:job-to-flow rendering a weekday calendar as cron 0 7 * * 1-5); no screen exists yet for the job to flow generator; covered by `tests/Unit/Service/JobToFlowGeneratorCalendarTest.php::testAWeekdayCalendarBecomesACron` (phpunit)
- GIVEN a job at 07:00 on Monday to Friday
- WHEN the generator runs
- THEN the generated flow's cron is `0 7 * * 1-5`

#### Scenario: the last day of the month is refused
@e2e exclude an OCC command (integriq:job-to-flow refusing dayOfMonth last with a reason naming the field); no screen exists yet for the job to flow generator; covered by `tests/Unit/Service/JobToFlowGeneratorCalendarTest.php::testInexpressibleCalendarsAreRefusedByName` (phpunit, the `last day of the month` case)
- GIVEN a job with `dayOfMonth: last`
- WHEN the generator runs
- THEN it refuses with a reason naming `dayOfMonth`, and no flow document is produced

### Requirement: A scheduled job without a user acts as the system (REQ-JSYS-001)

A job run started by the cron loop (`JobService::run()`) for a job without
`userId` MUST call its action inside OpenRegister's `SystemOperationContext`
(through `SystemWrite::run()`), for integriq's own bookkeeping and its target
writes alike. A job with `userId` MUST keep acting as that user. A run started
by a person (the run and test endpoints) or by an event delivery MUST NOT act as
the system, whatever the job carries. When OpenRegister cannot grant the
context, the run MUST be logged as an ERROR rather than run without it.

#### Scenario: a shipped synchronization job runs on a clean cron
@e2e exclude a background job (the cron loop running a job without userId inside SystemOperationContext) with no screen of its own; asserted by PHPUnit
- GIVEN an enabled, due job without `userId` and a cron process with no session user
- WHEN the cron loop runs it
- THEN its action runs inside the system-operation context and its writes are not refused as Anonymous
- AND the context has ended when the action returns or throws

#### Scenario: a job with a user keeps that user
@e2e exclude a background job (the cron loop running a job with userId as that user) with no screen of its own; asserted by PHPUnit
- GIVEN an enabled, due job with `userId: alice`
- WHEN the cron loop runs it
- THEN its action runs as alice, not as the system

#### Scenario: a person cannot run a job as the system
@e2e exclude a security property (POST /api/jobs/run/{id} and /api/jobs/test/{id} running the action as the caller, never the system) not observable in a page; asserted by PHPUnit
- GIVEN a job without `userId`
- WHEN a signed-in user runs it through the run or test endpoint
- THEN its action runs as that user, not as the system

### Requirement: A job with work left runs again on the next tick (REQ-JRES-001)

When a job's action returns `resumeSoon: true`, the scheduler SHALL set the
job's `nextRun` to now, so the next cron tick runs it again, instead of
advancing it by the job's interval. `SynchronizationAction` SHALL return
`resumeSoon: true` when the synchronization run's result carries `resume`
(a batched source with batches left; a batch whose download failed does not
carry it). A job that does not return the flag SHALL keep its interval.


#### Scenario: a batched synchronization continues on the next tick
@e2e exclude a background job (the scheduler setting nextRun to now when a synchronization action returns resumeSoon) with no screen of its own; asserted by PHPUnit

- **GIVEN** a synchronization job with a weekly interval whose run read one
  batch of a larger JSONL file
- **WHEN** the scheduler records the run
- **THEN** the job's `nextRun` is no later than the next minute

#### Scenario: a finished run keeps the interval
@e2e exclude a background job (the scheduler keeping the interval when the action does not return resumeSoon) with no screen of its own; asserted by PHPUnit

- **GIVEN** the same job whose run read the last batch
- **WHEN** the scheduler records the run
- **THEN** the job's `nextRun` is the run time plus its interval
