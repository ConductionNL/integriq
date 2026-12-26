# github-ids-on-contracts

## Why

Dossiq cases must not keep references from GitHub (integriq#5295). Today the GitHub package
writes `externalReference`, `externeSleutel`, `issueUrl` and `issueNummer` onto every synced case,
and uses `externalReference` on the case as its lookup key for "already linked". The issue's
contract already holds the link, so the case copies only tie dossiq's schema to GitHub.

## What changes

- The inbound issue's contract keeps the readable key (`owner/repo#n`) and the issue's address:
  `github-issue-facts` computes `key` and `url`, and the inbound commit step stores them through
  `originKeyPosition` and `originUrlPosition` (contract-origin-key-url, #5296).
- `github-issue-to-case`, `github-story-to-case`, `github-publish-outcome` and
  `github-merge-apply` stop writing the GitHub fields.
- `OpenRegisterIssueCaseStore`, `CaseChangeDetector`, `PublishCaseMapper` and `IssueCaseFields`
  read the reference through `ContractLinks` (#5297), including the publish guard of
  integriq#5252.

## Open point

The `github-issues` synchronization records two directions. An inbound issue's contract has the
issue reference as `originId` and the case as `targetId`; a published case's contract
(`github-case-publish`) has the case uuid as `originId` and the issue reference as `targetId`.
A read by core object has to look on both sides, or the publish flow has to record the inbound
direction. Settle this with #5297 before task 3.

## Out of scope

- Existing data: integriq#5302.
