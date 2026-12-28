# Tasks: tempo-ids-on-contracts

- [x] 1. Record the decision on derived uuids: they stay as stable internal ids (Ruben, 26 Dec 2026)
- [x] 2. `tempo-worklog-to-time-entry` writes no `sourceRef`. Verify: `TempoReconcilePagedTest::testTheImportWritesNoTempoReference`, `JiraTempoPackageParityTest`
- [x] 3. `tempo-reconcile` reads the `tempo-worklogs` contracts and marks their target entries. Verify: `TempoReconcilePagedTest`
- [x] 4. `tempo-worklog-outbound` reads the worklog id from the contract and saves a new worklog's id on a contract. Verify: `TempoWorklogOutboundPackageTest::testANewWorklogIdIsKeptOnTheContractNotTheEntry`, `testTheEntrysContractIsReadFirst`, `testASplitPartWithoutAContractIsNotWrittenBack`
- [ ] 5. Prove on cloud against one test worklog created in cloud and one synced from Tempo
