# issue-tracker-sync: delta for github-ids-on-contracts

## ADDED Requirements

### Requirement: A synced GitHub issue's references live on its contract, not on its case

The GitHub package MUST NOT write an issue URL, key, number or external reference onto a dossiq case. The issue's contract MUST keep the readable key (`owner/repo#n`) as `originKey` and the issue's address as `originUrl`. "Already linked" and "synced from another tracker" MUST be answered from the contract.

#### Scenario: A synced GitHub case holds no GitHub reference

- GIVEN a GitHub issue or story synced to dossiq
- THEN the case has no `externalReference`, `externeSleutel`, `issueUrl` or `issueNummer`
- AND the issue's contract has `originKey` (for example `Example-Org/Example-Repo#7`) and `originUrl`

#### Scenario: Already linked is read from the contract

- GIVEN a case published to GitHub
- WHEN `case-to-github-issue` runs again for it
- THEN it finds the existing issue through the contract and does not open a second one

#### Scenario: The publish guard reads the contract

- GIVEN a case whose contract comes from the Jira synchronization
- WHEN the GitHub publish runs
- THEN the case is not published, without reading `originSystem` from the case
