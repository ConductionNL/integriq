## ADDED Requirements

### Requirement: A synced lead or ticket holds no Jira id

A pipelinq lead or ticket written from a Jira CRM issue SHALL carry no `externalKey`, no
`externalSystem` and no Jira key in `channelMetadata`. The issue's `crm-issues` contract SHALL
hold the key as `originKey` and the browse address as `originUrl`.

#### Scenario: A synced lead or ticket holds no Jira id
- **GIVEN** a Jira CRM issue synced through `crm-issue-upsert`
- **WHEN** its lead or ticket is written
- **THEN** it has no `externalKey`, `externalSystem` or Jira key in `channelMetadata`
- **AND** its `crm-issues` contract has `originKey` (the key) and `originUrl` (the browse address)

### Requirement: Every lookup of a Jira key goes through the contract

A step that needs the Jira key of a lead or ticket SHALL read it with `contractLinks(<uuid>)`,
falling back to the old fields only for objects not migrated yet.

#### Scenario: Every lookup goes through the contract
- **GIVEN** a step that needs the Jira key of a lead or ticket
- **THEN** it reads the key with `contractLinks(<uuid>)`

### Requirement: Existing leads and tickets are cleaned

#### Scenario: Existing leads and tickets are cleaned
- **GIVEN** leads and tickets written before this change
- **WHEN** the migration runs (dry run first, then `--apply`)
- **THEN** their Jira fields are empty, each has its contract key, and nothing else changed
