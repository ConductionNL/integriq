## ADDED Requirements

### Requirement: A CRM issue's customer is its pipelinq client (REQ-JTS-060)

The CRM sync MUST link a lead or ticket to the pipelinq client whose name equals the customer of the
issue's Tempo account (trimmed, case-insensitive, not merged into another record) when exactly one
client matches, and MUST keep the customer's name in `submitterOrganisation` or
`reporterOrganisation`. It MUST NOT create a client, and MUST report per item why no client was
linked.

#### Scenario: One client has the customer's name
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit CrmIssueCompleteTest through OpenRegister's real mapping engine
- **GIVEN** a CRM issue whose Tempo account customer is "Gemeente X" and one client named "Gemeente X"
- **WHEN** `crm-issue-upsert` writes the lead or ticket
- **THEN** its `client` is that client's uuid and the organisation string is "Gemeente X"

#### Scenario: No client, or several, have the name
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit CrmIssueCompleteTest through OpenRegister's real mapping engine
- **GIVEN** a CRM issue whose customer no client has, or two clients have
- **WHEN** it is written
- **THEN** `client` is not written, the organisation string stays, no client is created, and `crmClient.match` is `none` or `several`

### Requirement: A lead carries its reporter and dates in its own fields (REQ-JTS-061)

The CRM sync MUST write the Jira reporter's display name and e-mail address as a lead's
`submitterName` and `submitterEmail`, Jira's created date as `submittedAt`, and the moment of the
last move into the current status (else the created date) as `stageEnteredAt`. It MUST NOT write the
reporter or the Jira key into `notes`.

#### Scenario: The reporter is the submitter
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit CrmIssueCompleteTest through OpenRegister's real mapping engine
- **GIVEN** a lead issue reported by Ruth Jansen (ruth@example.org) on 5 January 2026
- **WHEN** it is written
- **THEN** `submitterName` is "Ruth Jansen", `submitterEmail` "ruth@example.org", `submittedAt` the created date, and `notes` holds no "Aangemaakt door" line and no Jira key

### Requirement: Comments are notes of the lead or ticket (REQ-JTS-062)

The CRM sync MUST write every comment of a lead or ticket issue as a synced note of the lead or
ticket, from the scrubbed text, with the author resolved through `resolveUser` (else an external
author under the Jira name), the Jira date as `createdAt` and the comment id as the source id, and
MUST NOT write comment text into `notes`.

#### Scenario: A comment becomes a note
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit CrmIssueCompleteTest through OpenRegister's real mapping engine
- **GIVEN** a ticket issue with a comment by a mapped user
- **WHEN** it is written
- **THEN** the ticket has a note with that text, that author and the comment's date, and a second sync posts no second note

### Requirement: Watchers, attachments, due date and history are kept (REQ-JTS-063)

The CRM sync MUST write the watchers that resolve to accounts as `collaborators` (each once, without
the assignee), MUST store every attachment as a file of the lead or ticket with a contract on the
`crm-attachments` synchronization, MUST write a ticket's due date as `slaDeadline` (the end of that
day in the configured time zone) and its status history from the changelog as `statusChanges`.

#### Scenario: Watchers work on the lead
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit CrmIssueCompleteTest through OpenRegister's real mapping engine
- **GIVEN** a lead issue watched by two mapped users and one person without an account
- **WHEN** it is written
- **THEN** `collaborators` holds the two uids

#### Scenario: An attachment is fetched once
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit CrmIssueCompleteTest through OpenRegister's real mapping engine
- **GIVEN** a ticket issue with an attachment
- **WHEN** it is written twice
- **THEN** the ticket holds the file, and the second sync downloads nothing

#### Scenario: The due date is the SLA deadline
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit CrmIssueCompleteTest through OpenRegister's real mapping engine
- **GIVEN** a ticket issue due on 10 February 2026
- **WHEN** it is written
- **THEN** `slaDeadline` is 2026-02-10T23:59:59+01:00

### Requirement: The assignee assigns and owns a lead or ticket (REQ-JTS-064)

The CRM sync MUST write `assignee` on every lead and ticket: the account the Jira assignee resolves
to, or null when nobody is assigned or the assignee has no account, so a stored assignee is cleared.
It MUST pass the assignee as the write's `owner`.

#### Scenario: An unassigned issue is unassigned in pipelinq
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit CrmIssueCompleteTest through OpenRegister's real mapping engine
- **GIVEN** a ticket assigned to A in pipelinq whose Jira issue lost its assignee
- **WHEN** it is written
- **THEN** its `assignee` is empty

### Requirement: A ticket's channel metadata holds only what has no field (REQ-JTS-065)

The CRM sync MUST NOT write `externalKey`, `issueType` or `slaPolicy` into a ticket's
`channelMetadata`; it keeps the Jira project, the WBSO value and the labels (Jira labels and the epic).

#### Scenario: The bucket is cleaned
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit CrmIssueCompleteTest through OpenRegister's real mapping engine
- **GIVEN** a ticket issue in the SLA project with a label and a WBSO value
- **WHEN** it is written
- **THEN** `channelMetadata` is `{project, wbso, labels}`, the agreement is set, and the category comes from the issue type
