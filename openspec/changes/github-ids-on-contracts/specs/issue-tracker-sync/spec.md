# issue-tracker-sync: delta for github-ids-on-contracts

## ADDED Requirements

### Requirement: GitHub cases hold no GitHub ids

The GitHub package MUST NOT write an external reference, issue key, repository, number or address
onto a dossiq case. The issue's `github-issues` contract MUST keep the readable key (`owner/repo#n`)
as `originKey` and the issue's address as `originUrl`. Every step that needs the issue of a case, or
the case of an issue, MUST read it from the contract in either direction: inbound the issue is the
contract's origin and the case its target, a published case is the origin and the issue the target.
Until the migration has run, a case's old `externalReference` is the fallback.

#### Scenario: A synced GitHub case holds no GitHub reference

- GIVEN a GitHub issue or story synced to dossiq
- THEN the case has no `externalReference`, `externeSleutel`, `repository`, `issueNummer` or `issueUrl`
- AND the issue's contract has `originKey` (for example `Example-Org/example-repo#7`) and `originUrl`

#### Scenario: An issue finds its case through the contract

- GIVEN a case linked to issue `github:example-org/example-repo#7` by an inbound contract, or published to it
- WHEN the issue comes in again
- THEN the inbound flow finds that case and writes it by uuid, and no second case is opened

#### Scenario: Outbound reads the issue from the contract

- GIVEN a case without `externalReference` that a contract links to issue 7
- WHEN the case changes or gets a public note
- THEN the patch and the comment go to issue 7, and the contract wins over a stale `externalReference`

#### Scenario: Already linked is read from the contract

- GIVEN a case that a `github-issues` contract links to an issue
- WHEN `case-to-github-issue` runs for it
- THEN it answers `already linked` and no second issue is opened
- AND a publish writes no GitHub id on the case

### Requirement: Existing GitHub cases hand their ids to their contracts

`occ integriq:contracts:adopt-case-github-ids` SHALL page through every dossiq case. A GitHub case
(`externalReference` or `externeSleutel` `github:<owner/repo>#<n>`) SHALL hand its key and address
to its inbound contract where that holds none; a case no contract links in either direction SHALL
get the inbound contract the flow's contract step would claim (its uuid derived from the
synchronization and the reference). The case SHALL then be saved without the GitHub ids,
silently. It SHALL be a dry run unless `--apply`.

#### Scenario: A dry run counts, an apply moves

- GIVEN GitHub cases with and without an inbound contract, and a published case
- WHEN the migration runs without `--apply`
- THEN nothing is saved and the counts name the contracts to create and update
- WHEN it runs with `--apply`
- THEN each case holds no GitHub id, an inbound contract holds the key and address, and a published case keeps its publish contract as it is
