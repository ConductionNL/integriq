# jira-tempo-sync: delta for jira-ids-on-contracts

## ADDED Requirements

### Requirement: A synced Jira issue's ids live on its contract, not on its case

The Jira package MUST NOT write a Jira key, browse address or origin marker onto a dossiq case.
The issue's `jira-issues` contract MUST keep the issue id as `originId`, the issue key as
`originKey` and its browse address as `originUrl`. Every step that needs the Jira key of a
case MUST read it from the contracts whose target the case is (the mapping function
`contractLinks`), and MAY fall back to `originSystem`/`originIdentifier` or the `externeSleutel`
property only for a case written before this change that has not been migrated yet. The case's
`identifier` stays the issue key on create: it is the value people search a case by, and it is
kept until the case page shows the contract's key (integriq#5301).

#### Scenario: A synced Jira case holds no Jira id

- GIVEN a Jira issue synced through `jira-issue-upsert` on a site
- WHEN its case is written
- THEN the case has no `externeSleutel`, `issueUrl`, `originSystem` or `originIdentifier`
- AND the issue's contract has `originKey` (for example `GO-42`) and `originUrl` (`<site>/browse/GO-42`)

#### Scenario: Write-back finds the issue through the contract

- GIVEN a case without Jira fields that is the target of a `jira-issues` contract with `originKey` `CON-42`
- WHEN its title, assignee, status or a public note changes, or a time entry on it is written to Tempo
- THEN `case-to-jira-issue-fields`, `case-to-jira-assignee`, `case-to-jira-transition`, `note-to-jira-comment`, `jira-note-pending` and `time-entry-to-tempo-worklog` target `CON-42`

#### Scenario: The contract wins over an old field

- GIVEN a case that still carries `originIdentifier` `CON-1` and whose contract has `originKey` `CON-2`
- THEN the write-back targets `CON-2`; without the contract key it targets `CON-1`

#### Scenario: The reconcile reads the key from the contract

- GIVEN a stored case of a configured project without the `externeSleutel` property
- WHEN the reconcile reads a page of cases
- THEN `jira-case-stored` and `jira-reconcile-page-ask` take its key from its contract

### Requirement: The GitHub publish guard reads the contract

`case-to-github-issue` MUST give the skip reason `synced from another tracker` for a case that
is the target of a contract of a synchronization other than `github-issues`, whether or not the
case carries `originSystem`. A case whose only contract is its own `github-issues` contract is not
blocked by this rule.

#### Scenario: A Jira case is never published to GitHub

- GIVEN a ready-to-publish case without `originSystem` that is the target of a `jira-issues` contract
- WHEN `case-to-github-issue` maps it
- THEN `skipReason` is `synced from another tracker`

### Requirement: Existing cases hand their Jira ids to their contracts

`occ integriq:contracts:adopt-case-jira-ids` MUST page through every dossiq case and, for a Jira
case (`originSystem` `jira-cloud`, or a Jira key in `externeSleutel`) that is the target of a
`jira-issues` contract (by slug or by the synchronization's uuid): set the contract's `originKey`
and `originUrl` where it holds none, then save the case silently without `originSystem`,
`originIdentifier`, `externeSleutel` and `issueUrl`, changing nothing else. A Jira case without
such a contract MUST be left as it is and counted. Without `--apply` it MUST only count.

#### Scenario: A dry run changes nothing

- GIVEN two Jira cases, one with a `jira-issues` contract, and one case of dossiq's own
- WHEN the command runs without `--apply`
- THEN nothing is saved and it reports 3 scanned, 2 Jira cases, 1 without a contract, 1 contract to update and 1 case to clear

#### Scenario: An apply moves the ids

- GIVEN a Jira case with a `jira-issues` contract that has no `originKey`
- WHEN the command runs with `--apply`
- THEN the contract gets the key and address, and the case is saved silently without its four Jira values

#### Scenario: A GitHub case is left alone

- GIVEN a GitHub case whose `externeSleutel` is `owner/repo#n`
- THEN the command does not count or change it

### Requirement: A synced Jira comment's id lives on its contract, not on its note

The Jira package MUST NOT write a Jira comment id or Jira account id onto a note
(`jiraCommentId`, the note's `externalId`, `metadata.originalAuthorId`). Every synced comment,
and every part of a long comment, MUST have a contract on the `jira-comments` synchronization whose
`originId` is the comment id (`<comment id>#<n>` for a part), whose target is the note, whose
`originKey` is the Jira author's account id and whose hash is the comment's last change. The
comment step MUST skip a comment whose contract is committed with the same hash, and MUST update
the contract's note when the hash changed. Write-back MUST read the comment id from this contract.
(Decided by Ruben on 28 Dec 2026, option A, integriq#5298.)

#### Scenario: A synced Jira comment holds no comment id

- GIVEN a Jira comment `10042` synced to a note through `jira-issue-children`
- WHEN its note is written
- THEN the note has no `jiraCommentId`, no `externalId` and no `metadata.originalAuthorId`
- AND a `jira-comments` contract has `originId` `10042` and the note as its target

#### Scenario: An unchanged comment is not written twice

- GIVEN a comment whose `jira-comments` contract is committed with the comment's `updated` as hash
- WHEN the issue is synced again and the comment did not change
- THEN no note is written or changed

#### Scenario: A long comment has a contract per part

- GIVEN a comment `10043` longer than `comments.maxChars`, cut into three parts
- THEN three contracts exist, with `originId` `10043#1`, `10043#2` and `10043#3`, each targeting its own note

#### Scenario: Write-back finds the comment through its contract

- GIVEN a note that is the target of a `jira-comments` contract with `originId` `10042`
- WHEN the note changes and `note-to-jira-comment` maps it
- THEN it targets Jira comment `10042`

### Requirement: Existing synced notes hand their Jira comment ids to contracts

`occ integriq:contracts:adopt-note-jira-ids` MUST page through every case that is the target of a
`jira-issues` contract, read its notes (`NoteReaderInterface::getNotesForObject`), and for each
note whose source system is `jira` and that carries a comment id (`externalId`): create a
`jira-comments` contract with that id as `originId`, the note as target and the note's
`metadata.originalAuthorId` as `originKey`, unless one exists already. A `jira-comments` contract
that holds the comment id but no target (a comment that was a note before the contracts existed)
MUST get the note as its target. Without `--apply` it MUST only count. A note people wrote in
dossiq MUST be left alone.

#### Scenario: A dry run changes nothing

- GIVEN a Jira case with two synced notes, one of which already has a `jira-comments` contract, and one note written in dossiq
- WHEN the command runs without `--apply`
- THEN nothing is saved and it reports 3 notes scanned, 2 Jira notes and 1 contract to create

#### Scenario: An apply links the notes

- GIVEN a synced note with `externalId` `10042` and no `jira-comments` contract
- WHEN the command runs with `--apply`
- THEN a `jira-comments` contract with `originId` `10042` targets the note, and a second run creates none

#### Scenario: A contract without a target gets the note

- GIVEN a `jira-comments` contract with `originId` `10043` and no target, and a synced note with that `externalId`
- WHEN the command runs with `--apply`
- THEN the contract targets the note and no second contract is created
