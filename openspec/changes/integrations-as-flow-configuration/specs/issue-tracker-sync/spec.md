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
