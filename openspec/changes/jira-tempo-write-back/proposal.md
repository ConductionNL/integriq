---
kind: code
depends_on: [jira-tempo-sync]
---

# Proposal: jira-tempo-write-back

## Summary

The Jira and Tempo package (`atlassian-jira-tempo`) only reads today. During January Conduction runs its own work on cloud while Jira and Tempo stay in use, so a change made in dossiq or humaniq has to reach Jira and Tempo too. This change adds the return direction as flows in the package, the same way the `github-issues` package writes back with `github-case-outbound` and `github-note-outbound`. No provider code is added.

## Why

Without a return direction the two sides drift apart from the first day: a case closed in dossiq stays open in Jira, a note never reaches the people who still read Jira, and hours booked in humaniq never reach Tempo, which bills from them.

## What changes

- `jira-case-outbound` and `jira-case-transition`: a change to the title, description or assignee, or to the status, of a case linked to a Jira issue updates that issue. A status runs the Jira transition the package settings map it to; a status without a mapped transition leaves the issue alone and records why on the case. The assignee is matched by e-mail; an unmatched user is recorded on the case instead of failing the write.
- `jira-note-outbound`: a public note on a linked case is posted as a comment on its issue, naming its cloud author. The Jira comment id is stored on the note, so the inbound sync does not create it again.
- `tempo-worklog-outbound`: a humaniq timesheet entry on a case linked to a Jira issue creates or updates its Tempo worklog, and the Tempo id is stored on the entry. A deleted entry does not delete the worklog: a delete stays manual.
- Every outbound flow ignores writes made by `jira-issue-upsert`, `jira-webhook`, `tempo-worklog-upsert` and `tempo-webhook`, so an inbound change is never echoed back.
- When a field changed on both sides between two syncs, the side with the newer update time wins and the overwritten value is logged on the case.
- A refused write shows on the case, and the nightly reconcile retries it.
- The read-only clause of REQ-JTS-004 now applies to the inbound synchronisations only.

Decisions (Ruben, 25 Dec 2026, integriq#5240): Jira gets status, comments, title, description and assignee; Tempo gets new and edited worklogs; latest change wins; writes go out with the existing `jira-cloud-api-token` and `tempo-cloud-api-token` credentials.

## Capabilities

### Modified

- `jira-tempo-sync`: adds the write-back requirements and narrows the read-only clause.
- `flow-sync-steps`: `convertFormat` gains `markdown` to `adf`, so a description written back to Jira keeps its structure (REQ-FSS-002).

## Impact

- Package `configurations/atlassian-jira-tempo`: four flows, their mappings and a `transitions` block in the package settings.
- One new PHP converter, `MarkdownToAdf` (with its inline and table parsers) in `lib/Twig/Format/`, registered next to `AdfToMarkdown`; `FormatConverter::convert()` may now return a document as well as a string. The flows use the node types the `github-issues` package already uses (`openregister.trigger-object` with `ignoreWritesFrom`, `openconnector.contract`, `integriq.contract-merge`, `openconnector.source-call`, `openconnector.contract-commit`).
