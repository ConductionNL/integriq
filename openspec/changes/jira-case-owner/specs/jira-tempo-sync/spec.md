## ADDED Requirements

### Requirement: A Jira case is owned by its behandelaar (REQ-JTS-036)

The Jira sync MUST set the owner of every case it writes to its `behandelaar` (the issue's
assignee) when that names an existing account, else to its `melder` (the reporter) when that does. A change of assignee in Jira MUST move the owner on the next write,
also when nothing else on the case changed. An issue with neither person MUST leave the owner as
it is.

#### Scenario: A case is owned by its behandelaar
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseOwnerTest through OpenRegister's real mapping engine
- **GIVEN** a Jira issue with an assignee mapped to a cloud uid
- **WHEN** `jira-issue-upsert` writes its case
- **THEN** the case owner is that uid

#### Scenario: No assignee, the melder owns it
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseOwnerTest
- **GIVEN** an issue without an assignee, or with an assignee who names no existing account
- **WHEN** `jira-issue-upsert` writes its case
- **THEN** the case owner is the reporter's uid

#### Scenario: A reassignment moves the owner
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseOwnerTest and OpenRegister's ObjectWriteNodeOwnerTest
- **GIVEN** a case owned by A whose Jira assignee changes to B
- **WHEN** the webhook or the poll syncs it
- **THEN** the owner becomes B

### Requirement: A resync stamps the origin on older Jira cases (REQ-JTS-037)

A plain resync through `jira-issue-upsert` MUST write `originSystem` `jira-cloud` and
`originIdentifier` the issue key on every readable issue's case, including a case written before
the marker existed, so one resync corrects owner, melder, behandelaar and origin together.

#### Scenario: Older Jira cases get their origin
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseOwnerTest
- **GIVEN** a case the Jira sync wrote before the origin marker, without `originSystem`
- **WHEN** the resync runs `jira-issue-upsert` over its issue
- **THEN** the case carries `originSystem` `jira-cloud` and `originIdentifier` the issue key
