# Delta: jira-tempo-sync

## ADDED Requirements

### Requirement: A time entry holds no Tempo reference (REQ-JTS-030)

A humaniq time entry written from a Tempo worklog MUST NOT carry the Tempo worklog id or any other Tempo reference. The Tempo worklog id MUST be kept on the synchronization contract of `tempo-worklogs` (origin id the worklog, target id the entry). `tempo-reconcile` and `tempo-worklog-outbound` MUST find the worklog through that contract. Ids derived from an outside id (`employeeId`, `projectId`, the entry uuid) MAY stay as stable internal ids.

#### Scenario: A synced worklog holds no Tempo reference
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** a Tempo worklog synced to humaniq
- **WHEN** its time entry is written
- **THEN** the entry has no `sourceRef`, and its contract holds the worklog id

#### Scenario: A worklog written from cloud is kept on a contract
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** a time entry created in cloud and written to Tempo as a new worklog
- **WHEN** Tempo answers with the worklog id
- **THEN** the id is saved on a `tempo-worklogs` contract targeting the entry, and the entry only loses its refusal mark

#### Scenario: Derived ids follow the decision
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** the decision that derived uuids stay as stable internal ids
- **WHEN** a worklog is mapped
- **THEN** `employeeId`, `projectId` and the entry uuid are written as derived from the Jira account, project and worklog

#### Scenario: The reconcile marks the entry a contract targets
@e2e exclude a background flow; covered by the package unit tests
- **GIVEN** a `tempo-worklogs` contract whose worklog Tempo no longer holds
- **WHEN** `tempo-reconcile` runs
- **THEN** the entry the contract targets gets `sourceStatus` `removed-in-tempo`, and `active` again when the worklog returns
