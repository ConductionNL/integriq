## ADDED Requirements

### Requirement: The GitHub issue sync ships as configuration running as flows (REQ-ITS-020)

integriq MUST ship `configurations/github-issues/` with the source, mappings, synchronizations and flows of design D1 for both directions. Inbound changes MUST arrive through the flow webhook trigger and the poll flow. Outbound writes MUST be triggered by object and note events. A field conflict MUST be decided by the contract field merge (REQ-FSS-006). integriq MUST NOT contain a class, job or controller named after GitHub for the issue sync.

#### Scenario: The sync does not answer its own write
@e2e exclude covered by the GitHub Newman collection
- **GIVEN** an inbound issue change written to a case by `github-issue-inbound`
- **WHEN** the case's `object.updated` event fires
- **THEN** `github-case-outbound` does not start, because it ignores writes from the inbound flow

#### Scenario: The app's own comment is not filed again
@e2e exclude covered by the GitHub Newman collection
- **GIVEN** a public note sent to GitHub as a comment by the app
- **WHEN** the `issue_comment` delivery for it arrives
- **THEN** the sender filter drops it and no note is added

### Requirement: The old GitHub issue sync runs no more (REQ-ITS-021)

Once the github-issues package ships (REQ-ITS-020), the hand-written issue sync MUST NOT do new work. integriq MUST NOT register `IssueTrackerPollJob` as a background job, MUST NOT register the listeners that queue `IssueWriteBackJob`, and MUST remove scheduled instances of both jobs on upgrade. Connecting a GitHub App MUST NOT write `credentialId` into the app config `issue_tracker_sync` and MUST NOT create or change the `github-issues-webhook` consumer: the package's flows reach the App through their own `github-app` source and credential. The classes stay until the old sync is deleted (task 7.5).

#### Scenario: An upgrade removes the old jobs
@e2e exclude a repair step with no screen of its own; covered by PHPUnit RemoveSupersededSyncJobsTest
- **GIVEN** an instance with `IssueTrackerPollJob` and a queued `IssueWriteBackJob` scheduled
- **WHEN** the app upgrades
- **THEN** neither job is scheduled any more

#### Scenario: Connecting the App leaves the old sync alone
@e2e exclude a server-side callback; covered by PHPUnit GitHubAppManifestFlowTest
- **GIVEN** an administrator who creates a GitHub App from integriq
- **WHEN** GitHub sends the conversion back
- **THEN** the App's credential is stored and the app config `issue_tracker_sync` is not written

## MODIFIED Requirements

### Requirement: A dry run writes nothing (REQ-ITS-008)

A dry run MUST be a flow dry run (OpenRegister G-OR1): reads execute, every write is simulated and counted, and no object, note, contract or GitHub write happens.

#### Scenario: Dry-run counts
@e2e exclude covered by the Newman collection
- **WHEN** an admin dry-runs `github-issues-poll`
- **THEN** the run shows would-create, would-update and unchanged counts and the case list is unchanged

#### Scenario: A dry-run backfill only logs
@e2e exclude a server-side run with no screen of its own; covered by the Newman collection with recorded list responses
- **GIVEN** a dry run of `github-issues-poll` with three open issues in scope
- **WHEN** the backfill runs
- **THEN** the flow run lists three would-create outcomes, no case exists, and GitHub received only read calls

### Requirement: The sync has an admin screen drawn first (REQ-ITS-009)

The issue sync's configuration and run log MUST be the github-issues package's objects and flow runs. The admin settings page MUST NOT render the old issue sync screen; in its place, the section "Issue sync" MUST say that GitHub issues sync through the github-issues configuration package and link to integriq's flows.

#### Scenario: An administrator is pointed at the flows
- @e2e tests/e2e/issue-tracker-sync.spec.ts
- **GIVEN** an administrator on the Connections tab of integriq's admin settings
- **WHEN** the section "Issue sync" renders
- **THEN** it names the github-issues configuration package and links to the flows page, and no repository, label or user map field is shown
