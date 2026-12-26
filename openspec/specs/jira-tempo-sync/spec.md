# jira-tempo-sync Specification

## Purpose

How integriq keeps cloud cases and time entries in step with Jira issues and Tempo worklogs. This file grows as the changes for this capability are archived: so far it holds the write-back of a humaniq time entry to Tempo (`tempo-worklog-write-back`). The inbound sync (`jira-tempo-sync`) and the write-back of case changes (`jira-tempo-write-back`) merge into it when they are archived.

## Requirements

### Requirement: A timesheet entry becomes a Tempo worklog

A humaniq time entry on a case linked to a Jira issue MUST create or update its Tempo worklog through the flow `tempo-worklog-outbound`, naming the Jira account of the entry's employee as its author and the cloud author in its description. The Tempo worklog id MUST be stored on the entry. Deleting the entry MUST NOT delete the worklog. Writes by `tempo-worklog-upsert`, `tempo-webhook`, `tempo-worklogs-poll`, `tempo-reconcile` and the write-back itself MUST NOT start it.

#### Scenario: A timesheet entry becomes a Tempo worklog
@e2e exclude a background flow; covered by the package unit test against Tempo fixtures
- **GIVEN** a humaniq timesheet entry on a case linked to a Jira issue
- **WHEN** it is created or edited
- **THEN** the matching Tempo worklog is created or updated, naming the cloud author, and its Tempo id is stored on the entry

#### Scenario: A delete stays manual
@e2e exclude a background flow; covered by the package unit test
- **GIVEN** an entry with a stored Tempo id
- **WHEN** the entry is deleted
- **THEN** the worklog is not deleted

#### Scenario: An inbound worklog is never echoed
@e2e exclude a background flow; covered by the package unit test
- **GIVEN** an entry written by `tempo-worklog-upsert` or `tempo-webhook`
- **WHEN** the write is saved
- **THEN** `tempo-worklog-outbound` does not start
