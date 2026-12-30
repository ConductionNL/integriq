# exchange-jobs: delta for class-roster-vendor-sources

## ADDED Requirements

### Requirement: A class-roster import job may run every day on its own

A `class-roster` import job whose scope carries `recurrence: daily` MUST be stored
enabled, `queued`, with `singleRun` false and `interval` 86400, so the scheduler
runs it every day without the owning app asking again. When such a job's last run
ended (`succeeded`, `partial`, `failed` or `refused`) the next scheduler pass MUST
run it again, asking the owning app's gate as on the first run; a run still
`running` MUST NOT be started twice, unless it started more than a day ago: that run
died, so it MUST be recorded as `failed` with a reason that says it did not finish,
and the job runs again. A run MUST clear the previous run's error when it starts. A request whose scope carries any other
`recurrence`, or a `recurrence` on another target or direction, MUST be refused
with `recurrence-unsupported` and no job stored.

#### Scenario: The roster follows the school without a manual run
- GIVEN a school with a roster source, and learniq asking for a `class-roster` import with `recurrence: daily`
- WHEN a day passes
- THEN a class-roster import job has run on its own, not only when learniq asks for one single-run job
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobServiceTest.php::testADailyClassRosterImportIsARecurringJob` and `tests/Unit/Service/Exchange/ExchangeRecurrenceTest.php::testARecurringJobRunsAgainAfterItsLastRunEnded` (phpunit); backend behaviour with no browser surface

#### Scenario: A recurring run that died is picked up again
- GIVEN a daily class-roster import job whose status is `running` and whose `startedAt` is more than a day ago
- WHEN the scheduler runs it
- THEN the job runs again, and the earlier run is recorded as `failed` with a reason that says it did not finish
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobRunnerTest.php::testADailyRunThatDiedRunsAgain` (phpunit); backend behaviour with no browser surface

#### Scenario: A run still going is not started twice
- GIVEN a daily class-roster import job that started an hour ago and is still `running`
- WHEN the scheduler runs it
- THEN it does not start a second run
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobRunnerTest.php::testADailyRunStillGoingIsNotStartedTwice` (phpunit); backend behaviour with no browser surface

#### Scenario: A successful rerun clears the old error
- GIVEN a daily class-roster import job whose last run failed with an error message
- WHEN its next run succeeds
- THEN the job shows `succeeded` and no longer carries the old `exchangeError`
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobRunnerTest.php::testASuccessfulRerunClearsTheOldError` (phpunit); backend behaviour with no browser surface

#### Scenario: A recurrence another target does not offer is refused
- GIVEN integriq is installed
- WHEN learniq requests a `bron-rod` export with `recurrence: daily`
- THEN the event carries the refusal code `recurrence-unsupported` and no job row is created
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobServiceTest.php::testARecurrenceOnAnotherTargetIsRefused` (phpunit); backend behaviour with no browser surface
