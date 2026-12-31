# Job replay dry run is refused

## Why
A dry-run replay of a `job` trace called `JobService::executeJob()` with `forceRun: true`, so "dry run" ran the job for real and wrote a `job_log` (integriq#5743). `executeJob()` has no no-write path, and building one is a separate feature.

## What changes
- `ExecutionTraceService::replay()` refuses a non-forced replay of a `job` trace before any trace context is opened, with `ReplayRefusedException`.
- `ExecutionTracesController::replay()` answers 409 for it.
- REQ-005 of `execution-trace` says so and drops the job exception.
- A forced replay of a job trace is unchanged.
