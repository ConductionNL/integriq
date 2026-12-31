## MODIFIED Requirements

### Requirement: Dry-run replay performs no writes (REQ-005)
A dry-run replay of a `job`-entryPoint trace MUST be refused (HTTP 409) before any trace is opened, because a job has no side-effect-free mode. `JobService::executeJob()` MUST NOT be invoked.

#### Scenario: a dry-run replay of a job-entryPoint trace is refused
- **GIVEN** an `execution_trace` with `entryPoint: 'job'`
- **WHEN** an admin calls replay without `force`
- **THEN** the job is not run, no `job_log` or new trace is written, and the answer is 409 naming `force: true`

#### Scenario: a forced replay of a job-entryPoint trace still runs it
- **GIVEN** the same trace
- **WHEN** an admin calls replay with `force: true`
- **THEN** the job runs for real into a new trace
