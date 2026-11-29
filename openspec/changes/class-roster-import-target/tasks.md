# Tasks: class-roster-import-target

- [x] **1** `class-roster` as a landed import target (catalogue, dispatcher, job schema enum 1.4.0).
  - PHPUnit `ExchangeTargetDispatcherTest::testATargetWithoutAnAdapter` (class-roster import is handled), `LearniqExchangeJobsFragmentTest::testJobTargetEnumMatchesTheCatalogue`, `ExchangeErrorCodeCatalogueTest::testTheTargetCatalogue`, `ExchangeReadModelTest::testTargetsSayWhatIsHandled` (fifteen targets)
- [x] **2** `OneRosterClassRoster`: OneRoster classes and enrollments to class-roster records.
  - PHPUnit `OneRosterClassRosterTest`
- [x] **3** The read: fetch `classes`, `enrollments` and `users` from a OneRoster source, map them and hand them over when a `class-roster` import job for learniq runs (scope `source`, `externalSource`).
  - `OneRosterClassRosterRead` (OneRoster 1.1 `/ims/oneroster/v1p1`, `limit`/`offset` paging, bodies withheld from the call log) and `ExchangeJobRunner::readAndDispatch` (`source-missing`, `source-read-failed`). PHPUnit `OneRosterClassRosterReadTest`, `ExchangeImportLandingTest::testAClassRosterImportReadsItsSourceAndHandsTheClassesToLearniq`, `::testAClassRosterImportWithoutASourceFails`, `::testAFailingSourceEndsTheClassRosterImportFailed`
- [ ] **3b** Magister's and Somtoday's own APIs, for a school whose administration serves no OneRoster endpoint, and a recurring run (today learniq requests one single-run job per sync). Not built: each needs that vendor's institution-level onboarding (see the roster client's "Out of Scope").
- [ ] **4** Live with learniq: an import job of target `class-roster` lands a class, a joiner and a leaver through learniq's `ClassRosterSync` (learniq task 5.2).
