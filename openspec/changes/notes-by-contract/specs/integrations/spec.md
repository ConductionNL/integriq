## ADDED Requirements

### Requirement: A synced comment's note holds no outside id

A note made from a Jira or GitHub comment SHALL hold no comment id or author id. A contract on the `jira-comments` or `github-comments` synchronization SHALL link the comment to the note.

#### Scenario: A synced comment's note holds no outside id
- GIVEN a Jira or GitHub comment synced to a case, lead or ticket
- THEN its note has no `externalId`, `originalAuthorId`, `jiraCommentId` or `githubLogin`, and a `jira-comments`/`github-comments` contract links the comment to the note

#### Scenario: A comment seen again is not copied twice
- GIVEN a comment whose contract names its note
- WHEN the comment is read again
- THEN no second note is made; an edited comment updates the note (`sync`)

#### Scenario: A note sent to Jira is not copied back
- GIVEN a public case note sent to Jira as a comment
- WHEN the next inbound pass reads that comment
- THEN it finds the note through the contract and makes no copy

#### Scenario: Existing notes are moved
- GIVEN notes written before this change
- WHEN the migration runs (dry run first, then `--apply`)
- THEN each has its contract, holds no outside id, and nothing else changed
