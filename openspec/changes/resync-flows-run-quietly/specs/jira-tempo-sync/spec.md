## ADDED Requirements

### Requirement: Resync and backfill flows write without notifying

The reconcile and backfill flows SHALL declare `suppressEvents: true` on their trigger step, and the scheduled polls SHALL NOT.

#### Scenario: A reconcile runs
- **GIVEN** `jira-reconcile` and `tempo-reconcile`
- **WHEN** they run
- **THEN** their trigger declares `suppressEvents: true` and the sub-flows they start write quietly

#### Scenario: A scheduled poll runs
- **GIVEN** `jira-issues-poll`, `tempo-worklogs-poll`, `crm-poll` and `github-issues-poll` on their schedule
- **WHEN** they run
- **THEN** they do not suppress events and the regular sync notifies

#### Scenario: A resync is started by hand
- **GIVEN** a resync or backfill started by hand
- **WHEN** it is run with `context.suppressEvents: true`
- **THEN** every case, lead, ticket and time entry it writes is quiet

#### Scenario: The README explains it
- **GIVEN** the README resync steps
- **WHEN** the coordinator follows them
- **THEN** they say to start the resync run with `suppressEvents` and to leave the scheduled sync without it
