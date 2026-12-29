# Delta: issue-tracker-sync

## ADDED Requirements

### Requirement: A synced case is assigned to the issue's first mapped assignee, and unassigned otherwise (REQ-ITS-041)

The GitHub package SHALL write the case's `assignee` as the first of the issue's assignees that `settings.userMap` maps to a Nextcloud user, and SHALL write it empty when the issue has no assignee or only unmapped ones. It SHALL own the case by that user, else by `settings.unassignedOwner`, else by the run identity. It MUST NOT write a GitHub login as a user, and SHALL report the unmapped logins.

#### Scenario: The first mapped assignee is the case's assignee
@e2e exclude backend sync with no screen of its own; covered by GitHubIssueCompleteCaseTest through OpenRegister's mapping engine
- **GIVEN** an issue assigned to an unmapped login and then to a login the user map knows
- **WHEN** `github-issue-inbound` writes its case
- **THEN** the case's `assignee` is the mapped user, and the case is owned by that user

#### Scenario: An unassigned issue is an unassigned case
@e2e exclude backend sync with no screen of its own; covered by GitHubIssueCompleteCaseTest through OpenRegister's mapping engine
- **GIVEN** an issue with no assignee, or with only logins the user map does not know
- **WHEN** it is synced
- **THEN** the case's `assignee` is empty, no login is written as a user, and the unmapped logins are in `facts.unmapped`

### Requirement: An issue's labels are its case's tags (REQ-ITS-042)

The GitHub package SHALL write an issue's labels as the case's `tags` for every issue and SHALL NOT write them as a property. A tag with the publication prefix SHALL be kept. The merge, the story structure, the story status, the outbound write and the publish candidate SHALL read the labels from the tags, without the publication tags.

#### Scenario: Labels become tags and the publication tag stays
@e2e exclude backend sync with no screen of its own; covered by GitHubIssueCompleteCaseTest through OpenRegister's mapping engine
- **GIVEN** a stored case with the tags `publicatie:klaar` and `old`, and its issue labelled `bug`
- **WHEN** it is synced
- **THEN** the case's tags are `bug` and `publicatie:klaar`, and it has no `labels` property

#### Scenario: A tag changed on the case is written to the issue
@e2e exclude backend sync with no screen of its own; covered by GitHubIssueCompleteCaseTest through OpenRegister's mapping engine
- **GIVEN** a linked case whose tags changed to `bug`, `wens` and `publicatie:klaar`
- **WHEN** `github-case-outbound` runs
- **THEN** the issue patch sets the labels `bug` and `wens`

### Requirement: A synced case carries the issue's dates, author and outcome (REQ-ITS-043)

The GitHub package SHALL write the day the issue was opened as `startDate`, the day it was closed as `endDate` (cleared when the issue is reopened), and the milestone's due date as `plannedEndDate` while the case has no planned end date. It SHALL give the case an initiator role for the issue's mapped author, of the case type's role type with `genericRole: initiator`, and SHALL write no role for an unmapped author. A closed issue SHALL get a `result` of the type `settings.resultTypes` names for the case type and the issue's state reason. The case SHALL be written as an import (`lifecycle: import`).

#### Scenario: A closed issue lands with its dates and result
@e2e exclude backend sync with no screen of its own; covered by GitHubIssueCompleteCaseTest through OpenRegister's mapping engine
- **GIVEN** an issue opened on 2026-03-01, closed as `not_planned` on 2026-04-02, with a milestone due on 2026-05-01, and a result type configured for `not_planned`
- **WHEN** it is synced
- **THEN** the case's `startDate` is 2026-03-01, `endDate` 2026-04-02, `plannedEndDate` 2026-05-01, and `result` the issue's result of that type

#### Scenario: The author is the initiator
@e2e exclude backend sync with no screen of its own; covered by GitHubIssueCompleteCaseTest through OpenRegister's mapping engine
- **GIVEN** an issue whose author the user map knows, and a case type with an initiator role type
- **WHEN** it is synced
- **THEN** the case gets a role of that type with the author as participant
- **AND** for an author the user map does not know, no role is written and the login is reported in `facts.unmappedAuthor`

### Requirement: The poll files an issue's comments as notes with their own time (REQ-ITS-044)

On the poll, the GitHub package SHALL read the comments of an issue that has any, through the source's rate pacing, and file each as a note on its case once (by comment id), with the comment's own time. A note's text SHALL be the comment's text without a link; the login, the comment's address and its times SHALL be the note's source fields and metadata. The webhook SHALL file a comment the same way. `pollComments: false` SHALL turn the backfill off.

#### Scenario: A backfilled comment keeps its time and carries no link
@e2e exclude backend sync with no screen of its own; covered by GitHubIssueCompleteCaseTest through OpenRegister's mapping engine
- **GIVEN** an issue with a comment by a login the user map does not know, written on 2026-02-03
- **WHEN** the poll hands the issue to `github-issue-inbound`
- **THEN** the comment is a note dated 2026-02-03, filed under the run identity, whose text holds no link and whose metadata names the login

### Requirement: One failing repository does not stop the poll (REQ-ITS-045)

`github-issues-poll` SHALL log and skip a repository whose read fails, hold that repository's cursor, and go on with the other repositories.

#### Scenario: An empty repository is skipped
@e2e exclude backend sync with no screen of its own; covered by TempoAndGitHubPollSlicesTest
- **GIVEN** two repositories in scope, the first of which answers 409
- **WHEN** the poll runs
- **THEN** the first is logged and keeps its cursor, and the issues of the second are synced

## MODIFIED Requirements

### Requirement: The GitHub package writes what the hand-written issue sync writes (REQ-ITS-021)

For the same GitHub issue, comment or case change and the same settings, the mappings of `configurations/github-issues` MUST give the payloads the IssueTrackerSync classes give: the inbound case, the note, the outbound issue patch and comment, and the publish candidate and its outcome fields. Where REQ-ITS-041 to REQ-ITS-044 say otherwise (the labels as tags, the assignee, the dates and result, a note without a link), the package follows those requirements.

#### Scenario: A labelled issue becomes the same case
@e2e exclude covered by GitHubIssuesPackageParityTest through OpenRegister's mapping engine
- **GIVEN** a synthetic issue with a label that maps to a case type
- **WHEN** `github-issue-facts` and `github-issue-to-case` run
- **THEN** the case equals what GitHubIssueMapper and IssueCaseMapper give, apart from the fields REQ-ITS-041 to REQ-ITS-043 add or move
