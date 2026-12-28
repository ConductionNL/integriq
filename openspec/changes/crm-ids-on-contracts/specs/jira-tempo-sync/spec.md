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

`occ integriq:contracts:adopt-crm-jira-ids` SHALL move the key of every lead and ticket that still
holds one onto its `crm-issues` contract and save the object without the Jira fields, silently.
Leads and tickets written before the upsert kept contracts have none: the migration SHALL ask Jira
for the issue id of the key and create the contract under the uuid the flow's contract step derives,
so the next poll updates that contract instead of adding one. It SHALL be a dry run unless `--apply`.

#### Scenario: Existing leads and tickets are cleaned
- **GIVEN** leads and tickets written before this change
- **WHEN** the migration runs (dry run first, then `--apply`)
- **THEN** their Jira fields are empty, each has its contract key, and nothing else changed

#### Scenario: A lead or ticket without a contract gets the one the flow would claim
- **GIVEN** a lead with `externalKey` `AQ-7` and no `crm-issues` contract
- **AND** Jira gives issue id `10042` for `AQ-7`
- **WHEN** the migration runs with `--apply`
- **THEN** a contract with `originId` `10042`, `targetId` the lead, `originKey` `AQ-7` and the browse address exists under the derived uuid
- **AND** the lead holds no Jira field
- **AND** a lead whose key Jira does not give keeps its fields and is counted as `noContract`
