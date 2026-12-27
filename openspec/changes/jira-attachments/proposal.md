---
kind: code
depends_on: [jira-tempo-sync]
---

# Proposal: jira-attachments

## Summary

Every Jira attachment is stored as a file of its dossiq case, so the archive on cloud.conduction.nl is complete once Jira is stopped. Inline media in descriptions and comments point at the stored file instead of at Jira.

## Why

Jira is being stopped and the cloud migration is also the backup (Ruben, 25 Dec 2026). The `atlassian-jira-tempo` package writes issues, comments, changelog-derived fields and relations, but no flow or mapping reads `fields.attachment`. The August inventory counted 1,439 issues with attachments. Images inline in descriptions and comments (`[media:<id>]`) point at Jira and break when Jira is gone.

## What changes

- A rule `jira-attachment-file` of type `fetch_file` in the package, on the `jira-cloud` source. It streams one attachment into the case's folder through the existing `fetch_file` path, which writes the body to a disk-backed temporary stream and never holds the file in a PHP string.
- A sub-flow `jira-issue-attachments`, called from `jira-issue-upsert` after the case is written. It explodes `issue.fields.attachment`, leaves out attachments already stored, and runs the rule once per attachment.
- A synchronization `jira-attachments` whose contracts link each Jira attachment id to its case, with the file name, address, author and date. The external id lives on the integriq contract, never on the case or the file.
- The `openconnector.fetch-file` step gets an opt-in `requireSaved`: a fetch that saved no file fails its item, so the contract records the error instead of being committed.
- Inline `[media:<id>]` references in the case description and in notes are rewritten to the stored file.
- A reconcile pass stores the files of cases written before this change.

## Out of scope

- Attachments of the HR project: the issue sync already leaves that project out, so its attachments are never read.
- Writing attachments back to Jira.
- Provider code. Where the flow engine lacks a capability, the gap is named in design.md; `requireSaved` is the one engine addition, generic to every fetch-file step.

## Impact

- `configurations/atlassian-jira-tempo/`: one rule, one sub-flow, a node in `jira-issue-upsert`, mapping changes for the media references, a reconcile step.
- Disk on cloud.conduction.nl: the attachment volume per project is measured before the backfill runs.
