# github-ids-on-contracts

## Why

Dossiq cases must not keep references from GitHub (integriq#5295, Ruben 26 Dec: core objects
carry no external ids, integriq contracts hold them). The GitHub package wrote `externalReference`
and the `externeSleutel`, `repository`, `issueNummer` and `issueUrl` properties onto every synced
case, and used `externalReference` as its lookup key. The issue's `github-issues` contract already
links the case to the issue, so the case copies only tie dossiq's schema to GitHub.

## What changes

- The inbound issue's contract keeps the readable key (`owner/repo#n`) and the issue's address:
  `github-issue-facts` computes `key` and `url`, the inbound commit step stores them
  (`originKeyPosition`, `originUrlPosition`).
- Two mapping functions read a contract in either direction: `contractExternalId(uuid, sync)`
  gives the outside id an object is linked to (inbound `originId`, published `targetId`), and
  `contractObjectId(externalId, sync)` gives the object an outside id is linked to.
- Inbound: `github-issue-inbound` finds the case through `facts.caseLookup` (the case either
  contract links, else a derived uuid no case has, because a read filter refuses an empty value),
  falls back to the old `externalReference` read for cases not migrated, and writes the case by
  uuid. A story's parent case comes from its parent issue's contract (`facts.parentUuid`).
  `github-issue-to-case`, `github-story-to-case` and `github-merge-apply` write no GitHub field;
  the four properties stay in `trackerProperties`, so a case that holds them loses them on its
  next write.
- Outbound: `case-to-github-issue-patch` and `note-to-github-comment` take the issue from the
  contract, falling back to `externalReference`, and give the reference as `target.reference`,
  which `github-case-outbound` and `github-note-outbound` use as their contract id. The label
  write of `github-case-outbound` matches the case by uuid. `case-to-github-issue` answers
  "already linked" from the contract too, and `github-publish-outcome` writes no GitHub field: a
  published case is the origin of its publish contract.
- The hand-written path (`IssueCaseMapper`, `PublishCaseMapper`) stops writing the four
  properties too. It still writes `externalReference`, because it finds its cases by that field
  and keeps no contracts; the parity test names that difference.
- Existing cases: `occ integriq:contracts:adopt-case-github-ids` (dry run unless `--apply`).
