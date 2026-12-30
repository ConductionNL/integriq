# Proposal: Jira CRM issues land complete in pipelinq leads and tickets

## Why
The CRM part of the Jira package wrote pipelinq leads and tickets that held only part of what Jira
knew, and hid the rest in free text. The customer was a name string next to an empty `client`
reference, the reporter and every comment were concatenated into `notes` with the Jira key, the
watchers, attachments, created date, due date and status history were dropped, and every object was
owned by the account the sync runs as. Jira is being shut down and cloud is the archive, so a lead or
ticket has to stand on its own (audit of 28 Dec 2026).

Tracking story: ConductionNL/integriq#5689.

## What changes
- `crm-issue-upsert` matches the customer of the issue's Tempo account to one pipelinq client by
  name (new mapping `crm-client`, after an object-read of the clients with that name) and writes it
  as `client`. Without exactly one match the name stays and no client is created.
- The reporter becomes the lead's `submitterName` / `submitterEmail`, Jira's created date its
  `submittedAt`, and the changelog (now read with each issue) its `stageEnteredAt` and a ticket's
  `statusChanges`. A ticket's due date becomes its `slaDeadline`.
- Comments become synced notes of the lead or ticket through the new sub-flow `crm-issue-notes`, from
  the scrubbed text, with the author resolved through `resolveUser`; `notes` holds no comment and no
  Jira key.
- Watchers are read when the issue has any and become `collaborators`.
- Attachments become files of the lead or ticket through the new sub-flow `crm-issue-attachments`,
  with contracts on the new `crm-attachments` synchronization, the approach of `jira-issue-attachments`.
- `assignee` is always written, null when nobody is assigned (Ruben, 28 Dec 2026), and the write
  passes the assignee as `owner`.
- A ticket's `channelMetadata` loses `externalKey`, `issueType` and `slaPolicy` (each has a field, or
  is the category, or is found by the SLA engine) and gains the Jira labels next to the epic.

## Out of scope
- Moving `externalKey` / `externalSystem` to contracts: ConductionNL/integriq#5295.
- Issue links and a parent other than an epic: neither a lead nor a ticket has a field for them.
- Enabling the CRM sync and the resync on cloud.conduction.nl: the coordinator does that.
