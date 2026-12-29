# Tasks: tempo-worklog-outbound-keeps-attributes

- [x] 1. `worklog-current` reads the worklog before the PUT, and a worklog Tempo cannot read is noted, marked and not written. Verify: `TempoWorklogAttributesTest::testTheUpdateReadsTheWorklogFirst`
- [x] 2. `tempo-worklog-request` merges the attributes. Verify: `testAnEditKeepsTheWbsoAndAccountAttributes`, `testAnUnknownAttributeSurvives`, `testAnEntryThatSaysNothingChangesNothing`
- [x] 3. A WBSO change on cloud is written. Verify: `testAWbsoChangeOnCloudIsWritten`
- [x] 4. A create sends the entry's attributes. Verify: `testACreateSendsTheEntrysAttributes`
- [x] 5. README and the Newman collection
