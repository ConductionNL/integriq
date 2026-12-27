# Tasks: import existing tracker issues as conduction-issues cases

- [x] 1.1 Write the OpenSpec change (where the configuration lives and how a tracker status maps onto a package status).
- [x] 1.2 `IssueSyncConfig::inboundStatusMap` and `statusFor(caseType, labels, state)`, with unit tests.
- [ ] 1.3 `IssueCaseMapper::caseFor()` writes `status` on create and on a changed state or label, with unit tests.
- [ ] 1.4 The example configuration for `conduction-issues` in `docs/features/issue-tracker-sync.md`.
- [ ] 1.5 Unit tests for both scenarios through `InboundIssueSync::applyIssue` (import, then a second run that updates).
