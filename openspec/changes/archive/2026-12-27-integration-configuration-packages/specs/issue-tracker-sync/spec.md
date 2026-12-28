## ADDED Requirements

### Requirement: The GitHub package writes what the hand-written issue sync writes (REQ-ITS-021)

For the same GitHub issue, comment or case change and the same settings, the mappings of `configurations/github-issues` MUST give the payloads the IssueTrackerSync classes give: the inbound case, the note, the outbound issue patch and comment, and the publish candidate and its outcome fields.

#### Scenario: A labelled issue becomes the same case
@e2e exclude covered by GitHubIssuesPackageParityTest through OpenRegister's mapping engine
- **GIVEN** a synthetic issue with a label that maps to a case type
- **WHEN** `github-issue-facts` and `github-issue-to-case` run
- **THEN** the case equals what GitHubIssueMapper and IssueCaseMapper give

### Requirement: Both GitHub routes are configuration (REQ-ITS-022)

The package MUST work with a GitHub App (signed JWT exchange, the App's webhook) and with a fine-grained token plus an organisation webhook registered through the generic webhook registration, without code for either. Its README MUST say when to pick which.

#### Scenario: The token route registers its organisation webhook
@e2e exclude covered by the GitHub Newman collection in WP7
- **GIVEN** the `github-api` source with a token credential and `webhook.variables.organisation`
- **WHEN** `github-org-webhook-ensure` runs
- **THEN** the source asks GitHub for `POST /orgs/{org}/hooks` with the flow's webhook address and keeps the hook id in its webhook state
