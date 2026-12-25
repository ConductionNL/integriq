# Tasks: jira-tempo-write-back

- [ ] 1. Map dossiq statuses to Jira transitions (per Jira workflow), in package settings (REQ-JTS-022)
- [ ] 2. `jira-case-outbound`: status, title, description, assignee (REQ-JTS-022)
- [x] 3. `jira-note-outbound`: public note to comment, storing the comment id (REQ-JTS-023). Verify: `tests/Unit/Configuration/JiraNoteOutboundPackageTest.php` (target, comment request, author line).
  - Not verified on a stack: the field that carries the note's author in the `object.noteAdded` payload (the mapping reads `actorDisplayName`, `authorName`, `actorId`, `author` in that order), and the `adopt: only` stamp. A note longer than the inbound `comments.maxChars` comes back split in parts whose ids carry `#n`, so the stamp on the whole note does not match them yet.
- [ ] 4. `tempo-worklog-outbound`: timesheet entry to worklog, storing the worklog id (REQ-JTS-024)
- [ ] 5. Echo guard on every outbound flow, as in `github-case-outbound` (REQ-JTS-025)
- [ ] 6. Conflict rule (latest update time wins) and its log line on the case (REQ-JTS-026)
- [ ] 7. Reconcile retries failed outbound writes (REQ-JTS-026)
- [ ] 8. Prove on cloud against one test issue and one test worklog
