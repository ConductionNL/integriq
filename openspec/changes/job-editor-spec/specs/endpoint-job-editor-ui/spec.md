# Delta: endpoint-job-editor-ui

## MODIFIED Requirements

### Requirement: Force run a job (REQ-EPJOBUI-004)

The "Force run" row action of a job SHALL open the run modal in test mode, which posts to `/api/jobs/test/{id}`.
That call is a force run: it ignores the job's schedule and its enabled flag and executes the job for real. The
modal MUST NOT call the action a test or a dry run.

#### Scenario: Testing a job
@e2e exclude covered by `tests/vitest/jobForceRunNotDryRun.spec.js` (vitest), which pins the modal's title, intro and request; the server-side force is `JobsController::test()`
- **WHEN** the user confirms the force-run modal of a job
- **THEN** the job runs once now, whatever its schedule or enabled flag says, and the result is surfaced

## REMOVED Requirements

### Scenario: Create prefills the interval and retention windows

No code sets 3600 or 86400 on the job form; the scenario had no backing.
