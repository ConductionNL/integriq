---
kind: code
depends_on: []
---

# Proposal: class-roster-import-target

## Summary

Integriq hands a school's classes to learniq as `class-roster` records, the kind learniq's `ClassRosterSync` already lands (learniq `enrolment-sync-classes-from-student-administration`, integriq#3888).

## Why

learniq built its half: `ExchangeImportLanding` lands target `class-roster` (one record per class: `externalId`, `externalSource`, `name`, `academicYear`, `programmeYear`, `learnerIds`, `teacherIds`), checked live on 25 Nov 2026. Integriq had no `class-roster` exchange target, so no import job could carry those records, and no mapping from a roster source to them. learniq's task 5.2 waits on that.

## What changes

- `class-roster` joins the exchange target catalogue (import) and the dispatcher's landed set, so an import job with that target hands its records to the owning app through `ExchangeRecordsReceivedEvent`, like `lvs-results`, `oso` and `migration-import`. The job schema's `exchangeTarget` enum gains it (job 1.4.0).
- `OneRosterClassRoster` maps a OneRoster 1.1/1.2 REST read of `classes` and `enrollments` (and the users' `username` where known) to those records: active classes only, active student and teacher enrollments only, so a leaver drops out and learniq withdraws them; school year from the first term's `schoolYear`, programme year from the first grade.

## Out of scope

- Magister's and Somtoday's own APIs and a recurring schedule (task 3b). The OneRoster read itself was added by task 3: a `class-roster` import job names its OneRoster source in its scope, and the runner reads it after the gate allowed the job.
