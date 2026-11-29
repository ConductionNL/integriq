# Tasks: class-roster-import-target

- [x] **1** `class-roster` as a landed import target (catalogue, dispatcher, job schema enum 1.4.0).
  - PHPUnit `ExchangeTargetDispatcherTest::testATargetWithoutAnAdapter` (class-roster import is handled), `LearniqExchangeJobsFragmentTest::testJobTargetEnumMatchesTheCatalogue`, `ExchangeErrorCodeCatalogueTest::testTheTargetCatalogue`, `ExchangeReadModelTest::testTargetsSayWhatIsHandled` (fifteen targets)
- [x] **2** `OneRosterClassRoster`: OneRoster classes and enrollments to class-roster records.
  - PHPUnit `OneRosterClassRosterTest`
- [ ] **3** The read: fetch `classes`, `enrollments` and `users` from a OneRoster source (then Magister, Somtoday), map them and start a `class-roster` import job for learniq.
- [ ] **4** Live with learniq: an import job of target `class-roster` lands a class, a joiner and a leaver through learniq's `ClassRosterSync` (learniq task 5.2).
