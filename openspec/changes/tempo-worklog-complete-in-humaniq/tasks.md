# Tasks: tempo-worklog-complete-in-humaniq

- [x] 1. Read humaniq's TimeEntry, LeaveRequest and Employee schemas and the TimeEntry stamp listener
- [x] 2. A worklog is booked only for a real Employee, owned by their account. Verify: `TempoWorklogCompleteTest::testTheEntryNamesTheRealEmployee`, `testTheUpsertBooksOnlyForARealEmployeeOwnedByThem`, `TempoWorklogEmployeeTest`
- [x] 3. A leave request names the real Employee, owned by their account. Verify: `TempoWorklogCompleteTest::testALeaveRequestNamesTheRealEmployee`, `testTheLeaveFlowWritesOnlyForARealEmployeeOwnedByThem`, `TempoLeavePackageTest`
- [x] 4. WBSO from the Tempo attribute, the case tag opt-in. Verify: `testWbsoFollowsTheTempoAttribute`, `testWithoutAWbsoAttributeTheFlagIsLeftOut`, `testACaseTagDecidesWbsoOnlyWhenOptedIn`
- [x] 5. Clocked start and end. Verify: `testAWorklogWithAStartTimeIsClocked`, `testSomeWorklogsStayBookedToTheirDay`
- [x] 6. No Jira key in the description. Verify: `testTheDescriptionIsNeverTheJiraKey`
- [x] 7. A resync links the case. Verify: `testAResyncLinksTheCaseThatArrivedLater`
- [x] 8. Project map. Verify: `testAMappedProjectBooksToTheRealProject`
- [x] 9. Outbound author through the Employee, local start time. Verify: `testTheOutboundAuthorIsTheEmployeesAccount`, `testAnOldImportedEntryStillFindsItsAccount`, `testAClockedEntryGivesTempoItsLocalStart`, `testTheOutboundFlowReadsTheEmployee`
- [ ] 10. Resync on cloud: clear the `tempo-worklogs` cursor and run `tempo-worklogs-poll` (coordinator)
