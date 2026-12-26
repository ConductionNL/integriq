# jira-tempo-sync: delta for jira-ids-on-contracts

## ADDED Requirements

### Requirement: A synced Jira issue's ids live on its contract, not on its case

The Jira package MUST NOT write a Jira key, address, comment id or origin marker onto a dossiq case or note. The issue's contract MUST keep the issue key as `originKey` and its browse address as `originUrl`, next to the issue id as `originId`. Every step that needs the Jira key of a case MUST read it from the contract.

#### Scenario: A synced Jira case holds no Jira id

- GIVEN a Jira issue synced through `jira-issue-upsert` on a site
- WHEN its case is written
- THEN the case has no `externeSleutel`, `issueUrl`, `originSystem` or `originIdentifier`
- AND the issue's contract has `originKey` (for example `GO-42`) and `originUrl` (`<site>/browse/GO-42`)

#### Scenario: A synced Jira comment holds no comment id

- GIVEN a Jira comment synced to a note
- THEN the note has no `jiraCommentId`

#### Scenario: Reconcile and write-back still find the issue

- GIVEN `JiraReconcile`, `CommentParts` and the case-to-Jira mappings
- WHEN they need the Jira key of a case
- THEN they read it from the contract, and their existing tests pass
