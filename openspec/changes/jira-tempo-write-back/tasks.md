# Tasks: jira-tempo-write-back

- [x] 1. Map dossiq statuses to Jira transitions (per Jira workflow), in package settings (REQ-JTS-022). `settings.transitions`, per project key with `*` for every project; an organisation overlay fills it. Verify: `JiraTempoOutboundPackageTest::testStatusRunsTheMappedTransition`.
- [ ] 2. `jira-case-outbound`: status, title, description, assignee (REQ-JTS-022)
  - [x] Status: flow `jira-case-transition`; a status without a transition leaves an internal note on the case with the reason. Verify: `JiraTempoOutboundPackageTest::testStatusRunsTheMappedTransition`.
  - [x] Title as the issue summary. Verify: `JiraTempoOutboundPackageTest::testTitleBecomesSummary`.
  - [x] Description: the case's Markdown as Atlassian Document Format through the new `markdown` to `adf` converter (`MarkdownToAdf`, REQ-FSS-002 delta), an emptied description clearing the issue's. Verify: `JiraTempoOutboundPackageTest::testDescriptionBecomesAdf`, `MarkdownToAdfTest` (round trip of the converter fixture).
  - [ ] Assignee by e-mail (`/rest/api/3/user/search`), an unmatched user recorded on the case.
- [x] 3. `jira-note-outbound`: public note to comment, storing the comment id (REQ-JTS-023). Verify: `tests/Unit/Configuration/JiraTempoOutboundPackageTest.php` (target, comment request, author line).
  - Not verified on a stack: the field that carries the note's author in the `object.noteAdded` payload (the mapping reads `actorDisplayName`, `authorName`, `actorId`, `author` in that order), and the `adopt: only` stamp. A note longer than the inbound `comments.maxChars` comes back split in parts whose ids carry `#n`, so the stamp on the whole note does not match them yet.
- [ ] 4. `tempo-worklog-outbound`: timesheet entry to worklog, storing the worklog id (REQ-JTS-024)
- [ ] 5. Echo guard on every outbound flow, as in `github-case-outbound` (REQ-JTS-025)
  - [x] The three Jira flows ignore `jira-issue-upsert`, `jira-issue-children`, `jira-webhook` and themselves. Verify: `JiraTempoOutboundPackageTest::testOutboundFlowsIgnoreInboundWrites`.
  - [ ] `tempo-worklog-outbound` ignores `tempo-worklog-upsert` and `tempo-webhook` (with task 4).
- [ ] 6. Conflict rule (latest update time wins) and its log line on the case (REQ-JTS-026)
  - [x] Jira newer than the case change: `jira-case-outbound` reads the issue's `fields.updated` before the write; when Jira changed the issue after the case change, the write is skipped and an internal note logs the case value the next sync overwrites (mapping `case-jira-conflict`). Verify: `JiraTempoOutboundPackageTest::testNewerJiraEditWins`.
  - [ ] Case newer than an unsynced Jira edit: log the Jira value the write replaces. Needs the issue's update time at the last inbound sync, which the case does not keep yet.
  - [x] The same check before a status transition (`jira-case-transition`). Verify: `JiraTempoOutboundPackageTest::testNewerJiraEditWins` (status line).
- [ ] 7. Reconcile retries failed outbound writes (REQ-JTS-026)
- [ ] 8. Prove on cloud against one test issue and one test worklog
