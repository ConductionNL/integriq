# crm-ids-on-contracts

## Why

Pipelinq leads and tickets must not keep ids, keys or URLs from Jira (integriq#5295): core objects
carry no external ids, integriq contracts hold them. The `crm-issue-to-lead` and
`crm-issue-to-ticket` mappings still wrote `externalSystem: 'jira'` and `externalKey: <issue key>`,
which ties pipelinq's data to the Jira sync. The CRM sync can only be replaced without touching
pipelinq when those two values live on the contract.

## What changes

- `crm-issue-facts` computes the browse address as `url` next to `key`.
- `crm-issue-upsert` gets an `openconnector.contract` step before the write and an
  `openconnector.contract-commit` step after it. The commit stores `crmFacts.key` as `originKey`
  and `crmFacts.url` as `originUrl` on the `crm-issues` contract. Notes and attachments follow the commit.
- `crm-issue-to-lead` and `crm-issue-to-ticket` stop writing `externalSystem` and `externalKey`.
- Nothing in the CRM flows reads those two fields back, so no lookup needs the fallback; a later
  step that needs the key reads it with `contractLinks(<uuid>)`.

## Decisions

- **Schema fields stay.** pipelinq's `externalSystem` and `externalKey` remain generic, unfilled fields.
- **`channelMetadata.project` and `channel: jira` stay.** They are not ids; the project is a
  category the pipelines group by. Revisit when pipelinq has its own field.

## Migration

`occ integriq:contracts:adopt-crm-jira-ids [--site=<Jira address>] [--apply]` moves the key of
existing leads and tickets onto their `crm-issues` contract (and the browse address when a site is
given), then saves the object without `externalSystem` and `externalKey`, silently. A lead or
ticket without a contract keeps its fields and is counted (`noContract`). Dry run unless `--apply`.
