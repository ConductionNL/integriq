# Delta: jira-tempo-sync

## MODIFIED Requirements

### Requirement: The sync is incremental, read-only and idempotent (REQ-JTS-004)

The inbound Jira synchronisations MUST select by `updated >= <cursor>` through `/rest/api/3/search/jql` with `nextPageToken`, and the inbound Tempo synchronisations by `updatedFrom`. They MUST run every 15 minutes, MUST honour `Retry-After`, MUST NOT write to Jira or Tempo, and MUST log counts only. A second run over unchanged data MUST change nothing. Writes to Jira and Tempo happen only in the outbound flows of REQ-JTS-022 to REQ-JTS-026.

#### Scenario: A second run changes nothing
@e2e exclude a background job; covered by Newman against recorded fixtures
- **GIVEN** a completed run against the fixtures
- **WHEN** the same run repeats
- **THEN** every object is skipped as unchanged and the cursor stays where it was

## ADDED Requirements

### Requirement: A case change is written to its Jira issue (REQ-JTS-022)

A change to the status, title, description or assignee of a case whose `originSystem` is `jira-cloud` MUST be written to the issue named by its `originIdentifier`: title, description and assignee by the flow `jira-case-outbound`, status by the flow `jira-case-transition`. A status MUST run the Jira transition that `settings.transitions` maps it to for the issue's project, or for every project under `*`. A status without a mapped transition MUST leave the issue alone and record the reason on the case. An assignee MUST be matched to a Jira account by e-mail; an unmatched user MUST be recorded on the case and MUST NOT fail the other fields of the write.

#### Scenario: A status change reaches Jira
@e2e exclude a background flow; covered by Newman against Jira fixtures
- **GIVEN** a case linked to a Jira issue
- **WHEN** its status changes in dossiq
- **THEN** the Jira transition mapped to that status runs; a status with no mapped transition leaves the issue alone and records why on the case

#### Scenario: Title, description and assignee reach Jira
@e2e exclude a background flow; covered by Newman against Jira fixtures
- **GIVEN** a case linked to a Jira issue
- **WHEN** its title, description or assignee changes in dossiq
- **THEN** the issue's summary, description or assignee is updated; the assignee is matched by e-mail, and an unmatched user is recorded on the case instead of failing the write

#### Scenario: An unmatched assignee is recorded, not failed
@e2e exclude a background flow; covered in part by JiraTempoOutboundPackageTest::testAssigneeIsLookedUpByEmail and ::testAssigneeFlowWritesOrRecordsTheUnmatchedUser (phpunit: the mapping finds the e-mail address, the route sends no match or several matches to the note); the flow is not run end to end against a Jira response
- **GIVEN** a case linked to a Jira issue whose assignee's e-mail address matches no Jira account
- **WHEN** the assignee changes in dossiq
- **THEN** the issue is left alone and an internal note on the case names the unmatched user

### Requirement: A public note becomes a Jira comment (REQ-JTS-023)

A public note on a case linked to a Jira issue MUST be posted as a comment on that issue by the flow `jira-note-outbound`. The comment MUST name the note's cloud author. The Jira comment id MUST be stored with the note, so the inbound sync recognises the comment and does not create a second note for it.

#### Scenario: A public note becomes a Jira comment
@e2e exclude a background flow; covered by Newman against Jira fixtures
- **GIVEN** a case linked to a Jira issue
- **WHEN** someone adds a public note
- **THEN** the note is posted as a comment on the issue, naming its cloud author, and its Jira comment id is stored so the inbound sync does not create it again

### Requirement: A timesheet entry becomes a Tempo worklog (REQ-JTS-024)

A humaniq timesheet entry on a case linked to a Jira issue MUST create or update its Tempo worklog through the flow `tempo-worklog-outbound`, and the Tempo worklog id MUST be stored on the entry. Deleting the entry MUST NOT delete the worklog.

#### Scenario: A timesheet entry becomes a Tempo worklog
@e2e exclude a background flow; covered by Newman against Tempo fixtures
- **GIVEN** a humaniq timesheet entry on a case linked to a Jira issue
- **WHEN** it is created or edited
- **THEN** the matching Tempo worklog is created or updated, and its Tempo id is stored on the entry; a deleted entry does not delete the worklog

### Requirement: An inbound change is never echoed (REQ-JTS-025)

Every outbound flow MUST ignore writes made by `jira-issue-upsert`, `jira-webhook`, `tempo-worklog-upsert` and `tempo-webhook`, and its own writes.

#### Scenario: An inbound change is never echoed
@e2e exclude a background flow; covered by Newman against Jira fixtures
- **GIVEN** a case or entry written by `jira-issue-upsert`, `jira-webhook`, `tempo-worklog-upsert` or `tempo-webhook`
- **WHEN** the write is saved
- **THEN** no outbound flow starts

### Requirement: The latest change wins and a refused write is retried (REQ-JTS-026)

When a field changed in dossiq and in Jira between two syncs, the side with the newer update time MUST win, and the overwritten value MUST be logged on the case. Before each outbound write the flow MUST read the issue's current `fields.updated` and the fields the write touches, and compare that time with the case's update time. When Jira is newer, the write MUST be skipped and an internal note MUST log the case value the next sync overwrites. When the case is newer, the write MUST go ahead and an internal note MUST log each Jira value it replaced that differs from the case's; a write that replaces nothing different MUST leave no note. A case or issue without an update time MUST count as the case being newer. When Jira or Tempo refuses an outbound write, the case MUST show the failure and the nightly reconcile MUST retry the write.

#### Scenario: The latest change wins
@e2e exclude a background flow; covered by Newman against Jira fixtures
- **GIVEN** a field changed in dossiq and in Jira between two syncs
- **WHEN** the next sync or outbound write meets the conflict
- **THEN** the side with the newer update time wins, and the overwritten value is logged on the case

#### Scenario: A newer Jira edit is kept
@e2e exclude a background flow; covered by Newman against Jira fixtures
- **GIVEN** a case linked to a Jira issue, and the issue changed in Jira after the case changed
- **WHEN** the outbound write reads the issue's update time
- **THEN** the write is skipped, and an internal note on the case logs the case value the next sync overwrites

#### Scenario: A newer case change replaces the Jira value and logs it
@e2e exclude a background flow; covered by Newman against Jira fixtures
- **GIVEN** a case linked to a Jira issue, whose title, description or status in Jira differs from the case's and changed before the case did
- **WHEN** the outbound write runs
- **THEN** the case's value is written to Jira, and an internal note on the case logs the Jira value it replaced

#### Scenario: A refused write is visible and retried
@e2e exclude a background flow; covered by Newman against Jira fixtures
- **GIVEN** Jira or Tempo refuses an outbound write
- **WHEN** the flow run fails
- **THEN** the case shows the failure, and the nightly reconcile retries it
