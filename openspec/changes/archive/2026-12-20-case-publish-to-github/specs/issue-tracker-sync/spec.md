## ADDED Requirements

### Requirement: A case is published as a new issue (REQ-ITS-010)

A case with a `publishTarget` of `<owner>/<repo>` or `private:<repo>`, the status "ready to publish" and no external reference MUST be publishable by an administrator through the flow action "Publish to GitHub", for one case or in bulk. A `publishTarget` of `archive` MUST never be published. integriq MUST first pass the title and body through the outbound content guard (REQ-OCG-001); on a hit it MUST store the redacted proposal on the case, set the case to "needs review" and not publish. Otherwise, or for a version a reviewer approved, it MUST create the issue (title, body, mapped labels; the case's public notes folded into the body, oldest first, an internal note never; a footer with the external key), record the sync hashes of what it wrote (REQ-ITS-007), and store `issueNummer`, `issueUrl` and the sync's external reference on the case, so that the two-way sync applies from then on. integriq MUST record which case the new issue belongs to as soon as the tracker answers the create, and the inbound leg MUST NOT create a case for an issue so recorded: the issue's own `opened` webhook can arrive before the case's link is saved. A case that already has an external reference MUST NOT be published again. Every call MUST use the shared GitHub App connection and the sync's request budget (REQ-ITS-002). With `dryRun: true` the action MUST list the planned issues and write nothing.

#### Scenario: A ready case becomes a linked issue
@e2e exclude a server-side write with no screen of its own; covered by PHPUnit against a recorded GitHub API and the Newman collection tests/postman/integriq-issue-tracker-sync.postman_collection.json
- **GIVEN** a case with `publishTarget` `example-org/example-repo`, status "ready to publish" and a clean body
- **WHEN** an administrator runs "Publish to GitHub" on it
- **THEN** one `POST /repos/example-org/example-repo/issues` is sent, the case carries the issue's number and URL and the reference `github:example-org/example-repo#<n>`, and running the action again sends nothing

#### Scenario: A body with personal data goes to review instead
@e2e exclude a server-side write with no screen of its own; covered by PHPUnit against a recorded GitHub API
- **GIVEN** a ready case whose body holds an e-mail address
- **WHEN** an administrator runs "Publish to GitHub" on it
- **THEN** no call is sent to GitHub, the case is "needs review", and its proposed body holds `[REDACTED:email]`

#### Scenario: The webhook of a just-published issue creates no second case
@e2e exclude a server-side race with no screen of its own; covered by PHPUnit InboundIssueSyncTest::testTheWebhookOfAJustPublishedIssueCreatesNoSecondCase
- **GIVEN** a case was just published as issue #42 and its link is not saved yet
- **WHEN** the `issues.opened` webhook for #42 arrives
- **THEN** no case is created, and once the link is saved the next event for #42 updates that one case

#### Scenario: Only public notes are folded into the body
@e2e exclude a server-side write with no screen of its own; covered by PHPUnit CasePublisherTest::testTheRunnerPublishesAReadyCaseWithTheAppToken
- **GIVEN** a ready case with two public notes and one internal note
- **WHEN** it is published
- **THEN** the issue body folds the two public notes, oldest first, and not the internal one

#### Scenario: A dry run lists the planned issues
@e2e exclude a server-side run with no screen of its own; covered by PHPUnit
- **GIVEN** `dryRun: true` and three ready cases, one with `publishTarget` `archive`
- **WHEN** the action runs on all three
- **THEN** it lists two planned issues and GitHub receives no call

#### Scenario: The publication status is a filterable tag
@e2e exclude a server-side write with no screen of its own; covered by PHPUnit PublishCaseMapperTest::testThePublicationTagMirrorsTheStatus
- **GIVEN** a case tagged `spoed` and `publicatie:klaar`
- **WHEN** publishing it ends in review
- **THEN** its tags are `spoed` and `publicatie:review-nodig`, so a list view filtered on the tag finds it
