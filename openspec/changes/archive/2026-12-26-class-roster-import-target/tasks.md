# Tasks: class-roster-import-target

- [x] **1** `class-roster` as a landed import target (catalogue, dispatcher, job schema enum 1.4.0).
  - PHPUnit `ExchangeTargetDispatcherTest::testATargetWithoutAnAdapter` (class-roster import is handled), `LearniqExchangeJobsFragmentTest::testJobTargetEnumMatchesTheCatalogue`, `ExchangeErrorCodeCatalogueTest::testTheTargetCatalogue`, `ExchangeReadModelTest::testTargetsSayWhatIsHandled` (fifteen targets)
- [x] **2** `OneRosterClassRoster`: OneRoster classes and enrollments to class-roster records.
  - PHPUnit `OneRosterClassRosterTest`
- [x] **3** The read: fetch `classes`, `enrollments` and `users` from a OneRoster source, map them and hand them over when a `class-roster` import job for learniq runs (scope `source`, `externalSource`).
  - `OneRosterClassRosterRead` (OneRoster 1.1 `/ims/oneroster/v1p1`, `limit`/`offset` paging, bodies withheld from the call log) and `ExchangeJobRunner::readAndDispatch` (`source-missing`, `source-read-failed`). PHPUnit `OneRosterClassRosterReadTest`, `ExchangeImportLandingTest::testAClassRosterImportReadsItsSourceAndHandsTheClassesToLearniq`, `::testAClassRosterImportWithoutASourceFails`, `::testAFailingSourceEndsTheClassRosterImportFailed`
- [x] **3b** Magister's and Somtoday's own APIs, for a school whose administration serves no OneRoster endpoint, and a recurring run (today learniq requests one single-run job per sync). Not built: each needs that vendor's institution-level onboarding (see the roster client's "Out of Scope").
- [x] **4** Live with learniq: an import job of target `class-roster` lands a class, a joiner and a leaver through learniq's `ClassRosterSync` (learniq task 5.2).
  - Live 29 Nov 2026 (sandbox: Nextcloud 34.0.6, MariaDB, nginx + php-fpm, OpenRegister main abdb1d7d, integriq development 37e5f14, learniq development 1a89622 with the `vo` example set). A OneRoster 1.1 fixture served `classes`, `enrollments` and `users` under `/ims/oneroster/v1p1` (one class `cls-live-3h1`, three pupils `u-001..003` with usernames `vo-leerling-001..003`, one teacher). Source `oneroster-school` pointed at it, with its host on `egress_allowed_hosts`. Each run: learniq's own `IntegriqExchangeClient::requestJob('class-roster', 'import', scope {source, externalSource: magister, tenantId})`, then `ExchangeJobRunner::run`.
  - Run 1: the job read the three collections (paged, `limit`/`offset`), handed one record over and ended `succeeded`, 1 of 1 accepted. learniq holds one cohort "3H1 live", 2026-2027, programme year 9, the three pupils, `syncChanges` 3.
  - Run 2, same roster: `succeeded`, `syncChanges` 0, still one cohort.
  - Run 3, after the cohort got a course: pupil 004 joined and 003 left. `succeeded`, learnerIds 001/002/004, `syncChanges` 2, and 004 holds an `active` enrolment with source `roster-sync`.
  - Run 4, the roster back to 001/002/003: 004's enrolment is `withdrawn` with "Left the class in the student administration", and 003 is enrolled. Still one cohort for `cls-live-3h1` from `magister`.
  - Run 5, the source down: the job is `failed` with `source-read-failed: oneroster-school answered /ims/oneroster/v1p1/classes with status 503.` and nothing was handed over.
  - Contract note: learniq stamps the job scope's `tenantId` on the cohort. A class-roster job asked for without it ends `failed` with every record rejected (`IMPORT-WRITE-FAILED`, OpenRegister refusing an empty `tenant_id`). learniq's requester must send `tenantId`, as the other learniq import targets do.

3b was not built; it moved to ConductionNL/integriq#5343 so this change could be archived.
