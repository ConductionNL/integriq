# jira-tempo-sync Specification

## Purpose

How integriq keeps cloud cases and time entries in step with Jira issues and Tempo worklogs. This file grows as the changes for this capability are archived: so far it holds the write-back of a humaniq time entry to Tempo (`tempo-worklog-write-back`) and the configuration packages that replaced the hand-written sync (`integration-configuration-packages`). The inbound sync (`jira-tempo-sync`) and the write-back of case changes (`jira-tempo-write-back`) merge into it when they are archived.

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

### Requirement: The package mappings write what the hand-written sync writes (REQ-JTS-033)

For the same Jira issue, comment, Tempo worklog or leave period and the same organisation values, the mappings of `configurations/atlassian-jira-tempo` MUST give the payload the hand-written JiraTempoSync classes gave: the same uuids, the same fields and the same values. Those classes and their parity tests were deleted once the packages had run on a reference stack (integriq#5509); the Newman collection `tests/postman/integriq-jira-tempo-flows.postman_collection.json` now holds the comparison against the cases and entries they wrote. The organisation values MUST reach the mappings only through the `jira-tempo-settings` mapping.

#### Scenario: A routed issue becomes the same case
@e2e exclude a background flow with no screen; covered by the Jira/Tempo Newman collection, J.30 to J.34 (the cases exist under the importer's uuids, with parent, relations and notes) and J.40 (a second run changes nothing)
- **GIVEN** a synthetic issue of a type the split profiles route, and the profiles as settings
- **WHEN** `jira-issue-facts` and `jira-issue-to-case` run
- **THEN** the case equals what the hand-written JiraIssueCaseMapper and JiraCaseSplit wrote, status history included

#### Scenario: A long booking splits the same way
@e2e exclude a background flow with no screen; covered by the Jira/Tempo Newman collection, J.35 to J.36 (the long worklog in the fixtures becomes its parts as separate entries) and J.41b (a second poll rewrites none of them)
- **GIVEN** a Tempo worklog of 55.5 hours
- **WHEN** `tempo-worklog-facts` and `tempo-worklog-to-time-entry` run per part
- **THEN** the entries, their uuids and their hours equal what the hand-written TempoWorklogMapper wrote

### Requirement: The packages ship complete and without organisation values (REQ-JTS-034)

Every flow step of a package MUST name a node type OpenRegister or integriq provides, every edge MUST join two steps of its flow, only a merge step MAY have more than one incoming edge, and every mapping, synchronization, source and sub-flow a step names MUST ship in the same package. No package file MAY hold a uuid, a custom field id or a Tempo account attribute: those belong in an organisation overlay.

#### Scenario: A package names a mapping it does not ship
@e2e exclude covered by ConfigurationPackagesTest
- **GIVEN** a flow step that names mapping `x` and no `mappings/x.json`
- **WHEN** the package test runs
- **THEN** it fails naming the step and the mapping

### Requirement: Old settings move into the configuration once (REQ-JTS-035)

On upgrade, integriq MUST copy the app-config values a package's `app-config-migration.json` lists into that package's configuration objects, once. It MUST remove the old app-config keys only after the flow the plan names has finished a run successfully. Running the step again MUST change nothing.

#### Scenario: The settings move before the flows run
@e2e exclude covered by MigrateSyncSettingsToConfigurationTest
- **GIVEN** a `jira_tempo_sync` value with a site, projects and a user map, and no migration recorded
- **WHEN** the repair step runs
- **THEN** the settings mapping, the source and the synchronizations carry those values, the migration is recorded, and `jira_tempo_sync` still exists

#### Scenario: The old keys go after a good run
@e2e exclude covered by MigrateSyncSettingsToConfigurationTest
- **GIVEN** a recorded migration and a `jira-issues-poll` flow whose last run succeeded
- **WHEN** the repair step runs
- **THEN** the old keys are deleted and the removal is recorded
