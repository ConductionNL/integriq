## ADDED Requirements

### Requirement: The package mappings write what the hand-written sync writes (REQ-JTS-033)

For the same Jira issue, comment, Tempo worklog or leave period and the same organisation values, the mappings of `configurations/atlassian-jira-tempo` MUST give the payload the JiraTempoSync classes give: the same uuids, the same fields and the same values. The organisation values MUST reach the mappings only through the `jira-tempo-settings` mapping.

#### Scenario: A routed issue becomes the same case
@e2e exclude covered by JiraTempoPackageParityTest through OpenRegister's mapping engine
- **GIVEN** a synthetic issue of a type the split profiles route, and the profiles as settings
- **WHEN** `jira-issue-facts` and `jira-issue-to-case` run
- **THEN** the case equals what JiraIssueCaseMapper and JiraCaseSplit give, status history included

#### Scenario: A long booking splits the same way
@e2e exclude covered by JiraTempoPackageParityTest
- **GIVEN** a Tempo worklog of 55.5 hours
- **WHEN** `tempo-worklog-facts` and `tempo-worklog-to-time-entry` run per part
- **THEN** the entries, their uuids and their hours equal TempoWorklogMapper's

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
