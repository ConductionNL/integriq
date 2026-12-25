## ADDED Requirements

### Requirement: A case synced from another tracker is never published (REQ-ITS-040)

A sync that writes cases from another tracker MUST record on every case it writes the connection
it came through in the case's `originSystem` and the tracker's own identifier in
`originIdentifier`; the Jira sync writes `jira-cloud` and the issue key. The GitHub publish
mapping MUST give a case with a non-empty `originSystem` the skip reason "synced from another
tracker", before any other reason, and the publish flow MUST make no GitHub call for it, also when
a reviewer approved a proposal. A case without an `originSystem` MUST be published exactly as
REQ-ITS-010 describes.

#### Scenario: A case synced from another tracker is never published
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit GitHubIssuesPackageParityTest through OpenRegister's real mapping engine and PublishCaseMapperTest
- **GIVEN** a dossiq case written by the Jira sync, so it carries `originSystem` `jira-cloud`
- **WHEN** someone sets a `publishTarget` and `publicatieStatus` `klaar`
- **THEN** `github-case-publish` skips it with `skipReason` "synced from another tracker", and no GitHub call is made

#### Scenario: A case created in dossiq still publishes
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit GitHubIssuesPackageParityTest ("ready public") and PublishCaseMapperTest
- **GIVEN** a case created in dossiq, without `originSystem`, with a target in the sync scope and status `klaar`
- **WHEN** the flow runs
- **THEN** it is published as before
