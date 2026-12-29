# Tasks

- [x] 1.1 `crm-client` mapping and the client object-read in `crm-issue-upsert`
- [x] 1.2 `crm-issue-to-lead`: submitter, `submittedAt`, `stageEnteredAt`, client, collaborators, `assignee` always; no comments or Jira key in `notes`
- [x] 1.3 `crm-issue-to-ticket`: `slaDeadline`, `statusChanges`, client, collaborators, `assignee` always; `channelMetadata` cleaned; `notes` empty
- [x] 1.4 `crm-issue-text` keeps each comment's id, dates and resolved author; `crm-comment-to-note` and the `crm-issue-notes` sub-flow
- [x] 1.5 `crm-assignee` resolves the watchers; `crm-issue-upsert` reads them when the issue has any
- [x] 1.6 `crm-issue-attachments` sub-flow and the `crm-attachments` synchronization
- [x] 1.7 The lead and ticket writes pass the assignee as `owner`; `crm-issues` reads the changelog
- [x] 1.8 Tests: `CrmIssueCompleteTest` through OpenRegister's real mapping engine; `CrmParityTest` keeps parity on the other fields
- [x] 1.9 README: what a lead or ticket gets from Jira, the flows to publish, the right the run account needs
- [ ] 1.10 After release: enable and resync the CRM flows on cloud (coordinator)
