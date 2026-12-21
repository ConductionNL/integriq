## ADDED Requirements

### Requirement: Jira and Tempo sync ship as configuration running as flows (REQ-JTS-030)

integriq MUST ship `configurations/atlassian-jira-tempo/` with the sources, mappings, synchronizations and flows of design D1. It MUST hold no value of any organisation. Every sync kind MUST run as an OpenRegister flow; every run MUST be a flow run with per-step input, output and error. integriq MUST NOT contain a class, job or controller named after Jira or Tempo.

#### Scenario: An admin traces an issue to its case
@e2e covered by the flow run Playwright test
- **GIVEN** a completed `jira-issues-poll` run
- **WHEN** the admin opens the synchronization `jira-issues` contracts and searches for an issue id
- **THEN** the contract shows the case uuid, the last sync time, the hash and the last error, and the flow run shows the step that wrote it

#### Scenario: No provider code remains
@e2e exclude static check
- **WHEN** `grep -rliE 'jira|tempo' lib/` runs after the cut-over
- **THEN** it finds only generic code and comments that name Jira as an example

### Requirement: The flows reproduce the old job's results (REQ-JTS-031)

Before the old code is deleted, a dry run of the flows and a dry run of the old job against the same sources and cursor MUST give identical counts per kind (design D9), and a second real run of the flows MUST be all unchanged.

#### Scenario: Parity on the recorded fixtures
@e2e exclude covered by the Newman parity collection
- **GIVEN** the recorded synthetic fixtures
- **WHEN** both dry runs complete
- **THEN** the counts of issues, results, notes, worklogs, leave, CRM and strippenkaart are identical

### Requirement: A frozen case identifier is kept (REQ-JTS-032)

An update of a case whose stored `identifier` differs from the Jira key MUST leave the identifier unchanged, count the write as `updated` and record the kept identifier in the contract's `note`. On create the identifier MUST be the Jira key.

#### Scenario: A case from the Python load
@e2e exclude covered by the Newman sync collection
- **GIVEN** a case with identifier `2026-4899` and the uuid of issue 10042
- **WHEN** issue 10042 syncs with a changed summary
- **THEN** the title changes, the identifier stays `2026-4899` and the outcome is `updated`

## REMOVED Requirements

### Requirement: Credentials are used without a session only inside OpenRegister's system operation (REQ-JTS-020)

**Reason**: webhook verification moves into OpenRegister's flow webhook trigger with a signature profile, and background calls use the flow's credential identity.
**Migration**: design D6.

### Requirement: Polling is only a safety net (REQ-JTS-011)

**Reason**: replaced by the poll guard step of `jira-issues-poll` and `tempo-worklogs-poll` (configuration).
**Migration**: the guard condition is part of the flow.
