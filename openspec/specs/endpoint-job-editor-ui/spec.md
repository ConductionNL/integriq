---
status: done
---

# endpoint-job-editor-ui Specification

## Purpose
Provides the editing and execution dialogs for endpoints and jobs. Users can edit an endpoint with register- and schema-aware selectors, configure a job's class, synchronization, and typed JSON arguments, and run or test-run a job or test a source directly against the backend with the response surfaced in the modal.


## Requirements

### Requirement: Endpoint edit modal (REQ-EPJOBUI-001)

The endpoint edit modal SHALL initialise an endpoint draft, fetch the available
registers/schemas/configurations, derive schema options for the selected register,
and persist the endpoint through the store. It supports closing and re-deriving
options on update.

#### Scenario: Editing an endpoint
- WHEN the user fills the modal and saves
- THEN `editEndpoint` persists the endpoint and the modal closes

#### Scenario: Register selection derives schema options
- WHEN a register is selected
- THEN `setSchemaOptions` populates the schema selector for that register
- @e2e exclude covered by `tests/vitest/endpointFormFieldsRender.spec.js` "reads both halves of the stored target and offers only the register's schemas" and 'clears the target on a new register and composes it from the picked schema' (vitest); a register that lists schemas offers only those (10, 11), a register that lists none offers every schema (10, 11, 12), and picking one writes the composed target; component behaviour with no separate browser surface

Notes: `EditEndpoint.vue` (9 methods/lifecycle).

### Requirement: Job form fields (REQ-EPJOBUI-002)

The Jobs index create/edit form SHALL expose every authorable job property — name,
description, job class, interval, the four scheduling flags (time sensitive, allow parallel
runs, enabled, single run), schedule-after, user id, log retention and error retention — in a
declared order, with the four flags laid out two-up. It SHALL present the job class as a
select over the Action classes the app ships, conditionally offer a Synchronization picker
that persists to `arguments.synchronizationId`, and serialise/parse JSON argument values.

Field order, labels, help text and the interval/log-retention create defaults SHALL come
from the `job` schema; the class option list, the flag grouping and the error-retention
prefill SHALL come from the page's `fieldOverrides`. The component SHALL NOT hardcode field
names other than for the synchronization conditional, whose target is a nested key no field
descriptor can address.

#### Scenario: Every authorable property is on the form

- WHEN the user opens "+ Add" on the Jobs index
- THEN the form renders name, description, job class, interval, the four scheduling flags,
  schedule-after, user id, log retention and error retention — in that order, taken from the
  schema's `order`, not alphabetically
- @e2e exclude covered by `tests/Unit/Settings/JobFormFieldOrderTest.php::testEveryAuthorablePropertyIsOrderedOnTheForm` (phpunit) and `tests/vitest/jobDraft.spec.js::emits one run per field, in order, when nothing is grouped` (vitest); every authorable property carries a unique `order` in the effective job schema and sorting on it gives name, description, job class, interval, the four flags, schedule-after, user id, log and error retention, and the form renders its fields in the given order

#### Scenario: Order and grouping are declared, not coded

- WHEN a field's `order` changes in the schema, or its `group` changes in the manifest
- THEN the rendered sequence and the grid layout follow, with no change to the component
- AND fields sharing a `group` are coalesced only while they remain consecutive, so `order`
  stays the single source of truth for sequence
- @e2e exclude covered by `tests/vitest/jobDraft.spec.js::splits a non-contiguous group into separate runs rather than reordering` (vitest); groupFieldRuns, which the form renders from (JobFormFields.fieldRuns), emits fields in the given declared order, coalesces a group only while its fields are consecutive and splits a non-contiguous group instead of reordering; 'coalesces four consecutive same-group fields into a single run' pins the shared grid run

#### Scenario: Selecting a job class

- WHEN the user picks a job class
- THEN the class is recorded, and the Synchronization picker appears directly beneath the
  class field when the chosen class is `SynchronizationAction`
- @e2e exclude covered by `tests/vitest/jobFormFieldsRender.spec.js::offers enum options with readable job class labels and writes the picked id` and `tests/vitest/jobFormFieldsRender.spec.js::appears after the job class for a synchronization job, lists the synchronizations and writes the nested id` (vitest); picking a class writes jobClass, and for SynchronizationAction the Synchronization picker is the next control after the class select and writes arguments.synchronizationId

#### Scenario: The class select preserves an off-list value

- WHEN a job holds a job class that is not in the offered list — a seeded
  `OCA\Integriq\BackgroundJob\Example*Job`, or an Action class registered by another app
- THEN the select displays that stored value instead of reading as unset, and saving the job
  does not silently replace it
- @e2e exclude covered by `tests/vitest/jobFormFieldsRender.spec.js::shows a stored job class the list does not offer instead of reading as unset` (vitest); a stored OCA\Integriq\BackgroundJob\ExampleCleanupJob outside the enum is the select's value, and rendering writes nothing back, so a save keeps it

#### Scenario: Schedule-after round-trips as RFC 3339 with an offset

- WHEN the user picks a date and time for schedule-after
- THEN the value persists as `YYYY-MM-DDTHH:mm:ss±hh:mm` — the offset is required, because
  the backend rejects a bare `YYYY-MM-DDTHH:mm`
- AND reopening the job shows the same local time
- AND clearing the field persists null rather than an empty string
- @e2e exclude covered by `tests/vitest/jobScheduleAfterClear.spec.js::persists RFC 3339 with an offset, reopens at the same local time, and clears to null` (vitest); the job form's date handler stores a picked moment as YYYY-MM-DDTHH:mm:ss±hh:mm, dateValueFromStored reads it back at the same local minute, and a cleared or invalid picker value is stored as null, not ''

#### Scenario: JSON argument round-trips

- WHEN the user edits a JSON argument field
- THEN the value is serialised and parsed, malformed JSON is rejected without clobbering the
  stored value, and a half-typed string is preserved while editing
- @e2e exclude covered by `tests/vitest/jsonFieldDrafts.spec.js::serialises, parses, refuses malformed JSON without clobbering, and keeps a half-typed draft` (vitest); the stored arguments object is shown serialised, a valid edit is parsed and stored, a half-typed malformed edit stores nothing (stored value kept, Invalid JSON error set) while the textarea keeps the draft, and empty text stores null

#### Scenario: The synchronization picker still writes arguments.synchronizationId

- WHEN the user picks a synchronization
- THEN it is written to `arguments.synchronizationId` — the key
  `SynchronizationAction::run()` reads at execution time — preserving every other argument
  the job carries, without mutating the existing arguments object
- AND clearing the pick removes the key rather than storing null

Notes: `JobFormFields.vue` + `jobDraft.js`; field configuration in
`lib/Settings/register.d/job-form-fields.json` and `pages[Jobs].config` of `src/manifest.json`.
Component-internal behaviour stays unit-level per this capability's `@e2e exclude` rationale
— the helpers are covered by `tests/vitest/jobDraft.spec.js`, which also pins the schema,
manifest and component against each other; the Add-modal surface stays covered by
`job-management` e2e.

### Requirement: Run a job (REQ-EPJOBUI-003)

The run-job modal SHALL trigger a job run against the backend, surface success/error,
and close.

#### Scenario: Running a job
- WHEN the user confirms the run-job modal
- THEN `runJob` invokes the backend and the outcome is surfaced
- @e2e exclude covered by `tests/vitest/v2ActionModals.spec.js::posts the run with its switches and shows the job result` (vitest); RunActionModal (which replaced RunJob.vue) posts the job run to /api/jobs/run/{id} on fire() and moves to its result step with the returned job log rendered

Notes: `RunJob.vue` (2).

### Requirement: Force run a job (REQ-EPJOBUI-004)

The "Force run" row action of a job SHALL open the run modal in test mode (`testJobHandler`), which
posts to `/api/jobs/test/{id}`. That call is a force run: `JobsController::test()` runs the same
`executeJob()` as the run action with `forceRun` on, so it ignores the job's schedule and its enabled
flag and executes the job for real. There is no dry-run mode for jobs, and the modal MUST NOT call the
action a test or a dry run.

#### Scenario: Testing a job
- WHEN the user confirms the force-run modal of a job
- THEN the job runs once now, whatever its schedule or enabled flag says, and the result is surfaced
- AND the modal says it executes the job for real and that it is not a dry run
- @e2e exclude covered by `tests/vitest/jobForceRunNotDryRun.spec.js::never calls the forced job run a test or a dry run, and says it executes for real` (vitest); the job test descriptor is titled "Force run job", its intro says it executes the job for real and is not a dry run, and it posts to /api/jobs/test/{id}; the server-side force (schedule and enabled flag ignored) is `JobsController::test()`, not asserted in the browser

Notes: `RunActionModal` with the `job/test` descriptor in `runTargets.js` replaced `TestJob.vue`.

### Requirement: Test a source (REQ-EPJOBUI-005)

The test-source modal SHALL issue a test call against the configured source, prettify
the JSON response for display, surface errors, and close.

#### Scenario: Testing a source
- WHEN the user confirms the test-source modal
- THEN `testSource` invokes the backend test call and `prettifyJson` formats the response

Notes: `TestSource.vue` (3).
