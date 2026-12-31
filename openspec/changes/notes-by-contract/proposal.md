# Notes synced from Jira and GitHub hold no outside id

## Why

A note synced from Jira or GitHub keeps the comment id (`externalId`) and the author's account id or login in its metadata. Those ids tie the notes of cases, leads and tickets to one tracker. Ruben decided on 28 Dec 2026 that a contract per comment holds them instead, so a tracker can be replaced without touching the notes.

## What changes

- Two contract-only synchronizations, `jira-comments` and `github-comments`, link each comment (`<id>#<part>` per part) to its note, with the author's account id or login as originKey.
- The inbound note steps match the part's contract first, post the note with `dedupe: noteId` and the note id the contract names, and commit the contract with the note they posted. They write no `externalId`, `originalAuthorId`, `jiraCommentId` or `githubLogin`.
- The outbound steps commit a `jira-comments` contract for the comment they sent instead of stamping the note.
- A migration `occ integriq:contracts:adopt-note-ids` (dry run unless `--apply`) moves the ids of existing notes into contracts.

It needs `dedupe: noteId` on OpenRegister's `openregister.object-note` (ConductionNL/openregister#20803).

## Impact

Configuration in `configurations/atlassian-jira-tempo/` and the GitHub configuration, one occ command. Tracking issue: ConductionNL/integriq#5744.
