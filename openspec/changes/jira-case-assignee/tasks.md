# Tasks

- [x] 1.1 `jira-issue-facts`: assignee, reporter and history actors through `resolveUser`; no invented uids; `melderName`, `typeKey`
- [x] 1.2 `jira-issue-to-case`: `assignee`, `initiatorDisplayName`, `priority`/`impact`/`urgency`, `confidentiality`, `caseType` through `typeCaseTypes`, definitions in single mode, custom fields in single mode, tags
- [x] 1.3 `jira-issue-upsert`: restricted issues imported, owner candidates, initiator role write
- [x] 1.4 `jira-case-relations`: Duplicate and Cloners to `relatedCases`
- [x] 1.5 `jira-watchers-to-followers`: `resolveUser`
- [x] 1.6 `case-to-jira-assignee` / `jira-case-assignee`: read `assignee`, unassign on empty
- [x] 1.7 `jira-tempo-settings`: `caseOwner`, `confidentiality`, `initiatorRoleTypes`, `linkRelations`, `priorityLevels`, `priorityPairs`, `propertyDefinitions`, `typeCaseTypes`
- [x] 1.8 Tests: `JiraCaseOwnerTest`, `JiraCaseFieldsTest`, `JiraTempoOutboundPackageTest` through OpenRegister's real mapping engine
- [ ] 1.9 After release: fill the new settings on cloud and run the resync (README step 11)
