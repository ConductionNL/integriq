# issue-tracker-sync Specification

## Purpose

Issues in an issue tracker and cases in a case system stay in sync in both directions. GitHub is the first tracker adapter and a dossiq case of a configured case type the first case target; a reviewed case can also be published as a new issue.

## Requirements

### Requirement: An administrator configures which issues sync to which cases (REQ-ITS-001)

integriq MUST hold an `issueTrackerSync` configuration with: the adapter (`github`), the repositories in scope (`owner/name`), a map from issue label to case type, a user map from GitHub login or email to a Nextcloud user id, the status map (REQ-ITS-005) and a `dryRun` switch. An issue in a repository outside the scope MUST NOT be read or written. An issue whose labels map to no case type MUST use the configuration's default case type, or be skipped when there is none.

#### Scenario: An issue in scope becomes a case of the mapped case type
@e2e exclude a server-side sync with no screen of its own; covered by the Newman collection tests/newman/issue-tracker-sync with recorded GitHub payloads
- **GIVEN** a configuration with repository `example-org/example-repo` in scope and label `bug` mapped to case type `Issue`
- **WHEN** the webhook receives an `issues.opened` event for an issue labelled `bug` in that repository
- **THEN** a case of type `Issue` exists with the issue's title and body, the repository, the issue number and the issue URL as its external key

#### Scenario: An issue outside the scope is left alone
@e2e exclude a server-side sync with no screen of its own; covered by the Newman collection tests/newman/issue-tracker-sync
- **GIVEN** a configuration that does not list repository `example-org/other-repo`
- **WHEN** the webhook receives an `issues.opened` event for that repository
- **THEN** no case is created and the delivery is logged as out of scope

### Requirement: The sync authenticates as a GitHub App installation within a request budget (REQ-ITS-002)

The GitHub adapter MUST authenticate with an installation token it mints from a GitHub App private key and installation id held in OpenRegister's credential broker. It MUST NOT accept a personal access token. The token MUST NOT be stored or logged. A run MUST pause when `X-RateLimit-Remaining` drops below the configured floor (default 500) and resume after `X-RateLimit-Reset`.

#### Scenario: A personal access token is refused
@e2e exclude a configuration check with no screen of its own; covered by PHPUnit on the configuration validator
- **GIVEN** an administrator who stores a credential of type personal access token for the GitHub adapter
- **WHEN** the configuration is saved
- **THEN** it is refused with a message that the sync needs a GitHub App installation

#### Scenario: The budget floor pauses a backfill
@e2e exclude a server-side run with no screen of its own; covered by PHPUnit with a recorded rate-limit response
- **GIVEN** a backfill and a GitHub answer with `X-RateLimit-Remaining: 499`
- **WHEN** the next page is due
- **THEN** the run pauses until `X-RateLimit-Reset` and logs why, and no further GitHub call is made before then

### Requirement: GitHub events update the case (REQ-ITS-003)

integriq MUST offer a webhook endpoint for the GitHub events `issues`, `issue_comment` and `label`, and MUST verify `X-Hub-Signature-256` with the `github` scheme of REQ-WHS-003 before it reads the body. A verified event MUST update the case's title, body, status, labels, assignees and milestone, and a new comment MUST become a case note. An unmapped login MUST be kept as the login and logged.

#### Scenario: An unsigned delivery is refused
@e2e exclude a webhook call with no screen of its own; covered by the Newman collection tests/newman/issue-tracker-sync
- **GIVEN** the webhook endpoint with a webhook secret
- **WHEN** a delivery arrives without a valid `X-Hub-Signature-256`
- **THEN** the answer is 401, and no case changes

#### Scenario: A comment becomes a case note
@e2e exclude a webhook call with no screen of its own; covered by the Newman collection tests/newman/issue-tracker-sync
- **GIVEN** a synced issue and its case
- **WHEN** an `issue_comment.created` event arrives from a mapped user
- **THEN** the case has a note with the comment text, authored by the mapped Nextcloud user, with a link to the comment

### Requirement: Polling backfills and catches missed events (REQ-ITS-004)

The sync MUST poll each repository in scope on a schedule and on demand, fetching only the issues changed since the stored cursor (REQ-016). The cursor MUST advance only after a complete fetch (REQ-017). The first run of a repository MUST backfill its open issues. Closed issues MUST be backfilled only when the configuration asks for it.

#### Scenario: A missed webhook is caught by polling
@e2e exclude a background job with no screen of its own; covered by PHPUnit with recorded list responses
- **GIVEN** a synced issue whose title changed on GitHub while the webhook was down
- **WHEN** the polling job runs
- **THEN** the case carries the new title, and the cursor moves to the newest `updated_at` seen

### Requirement: Case changes write back to the issue (REQ-ITS-005)

A change to a synced case's title, body, status, labels or notes MUST be written to the issue: title and body as edits, status through the configured status map to `state` and `state_reason`, labels as the mapped label set, and a new case note as an issue comment. A case status with no entry in the status map MUST NOT change the issue state; the sync MUST log it. Case notes marked internal MUST NOT be written to GitHub.

#### Scenario: Closing the case closes the issue as completed
@e2e exclude a server-side write with no screen of its own; covered by PHPUnit against a recorded GitHub API
- **GIVEN** a status map with case status `Afgehandeld` mapped to `closed` with `state_reason: completed`
- **WHEN** the case moves to `Afgehandeld`
- **THEN** the adapter sends `PATCH /repos/{owner}/{repo}/issues/{n}` with `state: closed` and `state_reason: completed`

#### Scenario: An internal note stays in the case
@e2e exclude a server-side write with no screen of its own; covered by PHPUnit against a recorded GitHub API
- **GIVEN** a synced case
- **WHEN** a case worker adds a note marked internal
- **THEN** no comment is posted to the issue

### Requirement: The later write wins per field and the loser is kept (REQ-ITS-006)

For each synced field the sync MUST compare a stored hash of the last synced value with both sides. When only one side changed, it MUST copy that side. When both changed, the later change MUST win, and the losing value MUST be written to the case's audit trail as an `issue-sync.conflict` entry naming the field, both values and both times. A losing value MUST NOT be dropped silently.

#### Scenario: Both sides edit the title
@e2e exclude a reconciliation rule with no screen of its own; covered by PHPUnit with two recorded changes
- **GIVEN** a case title edited at 10:00 and the issue title edited at 10:05, both after the last sync
- **WHEN** the sync reconciles the pair
- **THEN** both carry the issue's title, and the case's audit trail has an `issue-sync.conflict` entry with the case's 10:00 title

### Requirement: The sync never answers its own writes (REQ-ITS-007)

The sync MUST record the hashes of every value it writes before the write returns. An incoming event whose values equal the recorded hashes MUST change nothing. A webhook delivery whose `X-GitHub-Delivery` id was already processed MUST be ignored. An event sent by the GitHub App's own account MUST NOT trigger an outbound write.

#### Scenario: The echo of an outbound write is ignored
@e2e exclude a loop rule with no screen of its own; covered by the Newman collection tests/newman/issue-tracker-sync
- **GIVEN** the sync just wrote a new title to an issue
- **WHEN** GitHub sends the `issues.edited` event for that write
- **THEN** the case does not change, no audit trail entry is written, and no outbound call follows

#### Scenario: A repeated delivery is ignored
@e2e exclude a webhook call with no screen of its own; covered by the Newman collection tests/newman/issue-tracker-sync
- **GIVEN** a processed delivery with id `d-1`
- **WHEN** a delivery with id `d-1` arrives again
- **THEN** the answer is 200, and nothing changes

### Requirement: A dry run writes nothing (REQ-ITS-008)

With `dryRun: true` the sync MUST compute every change in both directions and write them to the run log as planned writes. It MUST NOT create or change a case and MUST NOT send a write to GitHub.

#### Scenario: A dry-run backfill only logs
@e2e exclude a server-side run with no screen of its own; covered by PHPUnit with recorded list responses
- **GIVEN** a configuration with `dryRun: true` and three open issues in scope
- **WHEN** the backfill runs
- **THEN** the run log lists three planned case creations, no case exists, and GitHub received only read calls

### Requirement: The sync has an admin screen drawn first (REQ-ITS-009)

integriq MUST offer an admin screen for the configuration of REQ-ITS-001 and the run log, including conflicts and unmapped users. The screen MUST follow a board published on identity.conduction.nl/screens before it is built.

#### Scenario: An administrator sees the last run and its conflicts
- @e2e tests/e2e/issue-tracker-sync.spec.ts
- **GIVEN** a sync that ran with one conflict and one unmapped user
- **WHEN** the administrator opens the issue-tracker sync screen
- **THEN** the last run shows the counts of created, updated and skipped cases, the conflict with both values, and the unmapped login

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
