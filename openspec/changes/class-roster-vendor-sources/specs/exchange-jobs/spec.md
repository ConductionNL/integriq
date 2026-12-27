# exchange-jobs: delta for class-roster-vendor-sources

## ADDED Requirements

### Requirement: A class-roster import job may run every day on its own

A `class-roster` import job whose scope carries `recurrence: daily` MUST be stored
enabled, `queued`, with `singleRun` false and `interval` 86400, so the scheduler
runs it every day without the owning app asking again. When such a job's last run
ended (`succeeded`, `partial`, `failed` or `refused`) the next scheduler pass MUST
run it again, asking the owning app's gate as on the first run; a run still
`running` MUST NOT be started twice. A request whose scope carries any other
`recurrence`, or a `recurrence` on another target or direction, MUST be refused
with `recurrence-unsupported` and no job stored.

#### Scenario: The roster follows the school without a manual run
- GIVEN a school with a roster source, and learniq asking for a `class-roster` import with `recurrence: daily`
- WHEN a day passes
- THEN a class-roster import job has run on its own, not only when learniq asks for one single-run job
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobServiceTest.php::testADailyClassRosterImportIsARecurringJob` and `tests/Unit/Service/Exchange/ExchangeRecurrenceTest.php::testARecurringJobRunsAgainAfterItsLastRunEnded` (phpunit); backend behaviour with no browser surface

#### Scenario: A recurrence another target does not offer is refused
- GIVEN integriq is installed
- WHEN learniq requests a `bron-rod` export with `recurrence: daily`
- THEN the event carries the refusal code `recurrence-unsupported` and no job row is created
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobServiceTest.php::testARecurrenceOnAnotherTargetIsRefused` (phpunit); backend behaviour with no browser surface

### Requirement: A class-roster import job may read a Magister or Somtoday source

A `class-roster` import job whose scope names a source of type Magister or
Somtoday MUST read that school's classes and their members through the vendor's
own API and map them onto the same class-roster record as a OneRoster read: one
record per active class holding `externalId`, `externalSource` (the vendor slug
when the scope names none), `name`, `academicYear`, `programmeYear`, `learnerIds`
and `teacherIds`. Pupils and teachers who left the class MUST be left out. A
source that refuses or answers without the collection MUST end the job `failed`
with `source-read-failed`, and no record MUST be handed over.

#### Scenario: A Magister school's classes reach learniq
- GIVEN a school whose administration is Magister and whose institution has onboarded the connector
- WHEN a class-roster import job runs for learniq
- THEN its classes, joiners and leavers arrive as class-roster records, as they do from a OneRoster source

#### Scenario: A Somtoday school's classes reach learniq
- GIVEN a school whose administration is Somtoday and whose institution has onboarded the connector
- WHEN a class-roster import job runs for learniq
- THEN its classes, joiners and leavers arrive as class-roster records, as they do from a OneRoster source
