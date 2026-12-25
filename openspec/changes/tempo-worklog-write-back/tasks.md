# Tasks: tempo-worklog-write-back

- [x] 1.1 Mapping from a timesheet entry to a Tempo worklog (`time-entry-to-tempo-worklog`)
- [x] 1.2 Flow `tempo-worklog-outbound` with the echo guard, storing the worklog id (`tempo-entry-created`, `tempo-entry-edited`, `tempo-worklog-sent-to-entry`)
- [x] 1.3 The worklog author: the user-map account whose employee uuid is the entry's `employeeId`, else the account mapped to the entry's cloud owner
- [x] 1.4 Unit tests against Tempo fixtures (`TempoWorklogOutboundPackageTest`)
- [ ] 1.5 Merge the delta into `openspec/specs/jira-tempo-sync/spec.md` when archiving, next to `jira-tempo-write-back`
