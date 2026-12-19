# Tasks: issue-tracker-sync

## 1. Ground truth

- [x] 1.1 Record GitHub webhook payloads (`issues.opened`, `issues.edited`, `issues.closed`, `issue_comment.created`, `label`) from GitHub's webhook documentation into `tests/fixtures/github-issues/`, with example repositories and logins only. Verify: the fixtures parse with the adapter's `parseEvent`.
  - Done 19 Dec 2026: `tests/fixtures/github-issues/` (issues opened, edited, closed, labeled; issue_comment created; label created; two list pages with a pull request to skip), shaped after GitHub's webhook and REST docs.
- [ ] 1.2 dossiq change `issue-case-tracker-fields`: the Issue case type in package `conduction-issues` gains repository, issue number, remote state, labels, assignees and milestone. Verify: `openspec validate --strict` in dossiq and the package import test.
  - Open as ConductionNL/dossiq#10061 (valid, `ConductionIssuesPackageTest` green); tick when it merges.
- [ ] 1.3 Draw the admin board (`IqIssueTrackerSync`) in the design-system repo and publish it on identity.conduction.nl/screens. Verify: the board URL renders.

## 2. Adapter and auth

- [ ] 2.1 `IssueTrackerAdapter` and `GitHubIssueAdapter` (list since cursor, get, update, comment, parse event). Verify: PHPUnit against the recorded fixtures.
  - Read half done 19 Dec 2026: `IssueTrackerAdapter` (list since cursor, get, parse event), `GitHubIssueAdapter`, `TrackerIssue`, `TrackerEvent`; `tests/Unit/Service/IssueTrackerSync/GitHubIssueAdapterTest.php` (8 tests). A next-page `Link` off the API origin is not followed, so the token stays on GitHub. The write verbs (update, comment) land with their caller in 4.1.
- [x] 2.2 GitHub App installation token from the credential broker, the personal-token refusal and the budget floor (REQ-ITS-002). Verify: PHPUnit for both scenarios.
  - 19 Dec 2026: `GitHubAppTokenProvider` (RS256 App JWT, `POST /app/installations/{id}/access_tokens`, token in memory only, renewed 2 minutes before expiry, personal-token and non-App credentials refused without echoing them) and `RequestBudget` (floor 500, pause until `X-RateLimit-Reset`); `tests/Unit/Service/IssueTrackerSync/GitHubAppAuthTest.php` (7 tests). Reading the App id, installation id and key from the credential broker joins the configuration in 3.x.

## 3. Inbound and polling

- [ ] 3.1 Webhook endpoint with the `github` signature rule, scope check and case create or update (REQ-ITS-001, REQ-ITS-003). Verify: Newman collection `tests/newman/issue-tracker-sync`.
  - Endpoint, scope and case write done 19 Dec 2026: `POST /api/issue-tracker/github/webhook` (`IssueTrackerWebhookController`) on the `github-issues-webhook` consumer (`X-Hub-Signature-256`, scheme `github`), `IssueSyncConfig` (app-config `issue_tracker_sync`), `IssueCaseMapper`, `InboundIssueSync` and `OpenRegisterIssueCaseStore` (register `dossiq`, schema `case`, found again by `externalReference`; `caseType` is the case type's uuid from the label map, the tracker fields are entries of the case's `properties` named after the conduction-issues package's property definitions, written beside the case's own entries, which are kept; `propertyDefinitions` in the configuration adds their ids); `tests/Unit/Service/IssueTrackerSync/InboundIssueSyncTest.php` and the Newman collection `tests/postman/integriq-issue-tracker-sync.postman_collection.json` (in `tests/postman`, where CI runs Newman). A comment event brings the case up to date and files the comment as a note through OpenRegister's `NoteWriterInterface`, under the mapped user of its author, or under the webhook's account with the login named and reported (`InboundIssueSyncTest`, 12 tests). Open before ticking: run the Newman collection on a stack with dossiq.
- [x] 3.2 Polling job with cursor and backfill (REQ-ITS-004). Verify: PHPUnit.
  - 19 Dec 2026: `IssueTrackerPollJob` (every 15 minutes, no parallel runs) -> `IssuePollRunner` (scope and `credentialId` check, App credential from the broker through `GitHubAppCredentialReader`, a fresh `RequestBudget`) -> `IssuePoller` / `RepositoryPoll` (cursor per repository in `PollCursors`, first backfill of open issues or `listAll` with `backfillClosed`, each issue through `InboundIssueSync::applyIssue`, cursor to the newest `updated_at` applied, a dry run logs and keeps the cursor). The pager now checks the budget before every page and stops with `RequestBudgetPaused` (REQ-ITS-002 scenario "The budget floor pauses a backfill"). `tests/Unit/Service/IssueTrackerSync/IssuePollerTest.php` (5 tests, including the dry-run backfill of REQ-ITS-008) and `IssuePollRunnerTest.php` (5 tests).

## 4. Outbound, conflicts and loops

- [x] 4.1 Case change listener that writes back title, body, status, labels and notes (REQ-ITS-005). Verify: PHPUnit against a recorded GitHub API.
  - Fields done 19 Dec 2026: `IssueCaseWriteBackListener` (OpenRegister `ObjectUpdatedEvent`) compares the two versions in memory with `CaseChangeDetector` (title, description, status, the `labels` tracker property; the case found by its `github:owner/name#n` reference, in scope only) and defers the GitHub call to `IssueWriteBackJob` through `ListenerDeferralService` (ADR-078), which runs it as the saving user through OpenRegister's `ActorForwardedRunInterface`. `IssueWriteBackRunner` reads the configuration at run time and builds the adapter with `GitHubAdapterFactory` (shared with polling); `OutboundIssueSync` sends one `PATCH /repos/{owner}/{repo}/issues/{n}` with title, body, labels and `state` / `state_reason` from the new `statusMap` configuration (`{"Afgehandeld": {"state": "closed", "state_reason": "completed"}}`); an unmapped status leaves the state alone and is logged, a dry run logs the planned fields and calls nothing. The adapter gained `update` and `comment`; writes go through the same request budget as reads. A save made by the inbound sync is marked by `InboundWriteGuard` and not written back (first half of REQ-ITS-007). `OutboundIssueSyncTest` (10 tests, including scenario "Closing the case closes the issue as completed") and `IssueWriteBackTest` (8 tests). Notes, same day: `IssueNoteWriteBackListener` (OpenRegister `ObjectNoteAddedEvent`) defers only a note with visibility `public` (design D8); `IssueNoteComment` reads the case's reference and the note's text in the job, and `OutboundIssueSync::postComment` posts it (`POST /repos/{owner}/{repo}/issues/{n}/comments`) or, in a dry run, logs it. Notes the inbound sync files from GitHub comments are marked by `InboundWriteGuard` too. Tests: `IssueWriteBackTest` (11, including scenario "An internal note stays in the case" and an end-to-end runner run with a generated App key against a recorded API) and `OutboundIssueSyncTest` (11).
- [ ] 4.2 Field reconciler with hashes and the audit trail conflict entry (REQ-ITS-006). Verify: PHPUnit.
- [ ] 4.3 Echo, delivery-id and own-account guards (REQ-ITS-007). Verify: Newman.
  - Delivery-id guard done 19 Dec 2026: `ProcessedDeliveries` keeps processed `X-GitHub-Delivery` ids in the distributed cache for a week; a repeat answers `duplicate` and changes nothing; a dry run does not use the id up (`InboundIssueSyncTest`, Newman IT.6). The echo-hash and own-account guards land with the outbound writer (4.1, 4.2).
- [ ] 4.4 Dry run (REQ-ITS-008). Verify: PHPUnit.

## 5. Screen and close out

- [ ] 5.1 Admin screen after the board (REQ-ITS-009). Verify: Playwright; drop the `@e2e exclude` line.
- [ ] 5.2 Admin docs, plus the GitHub App setup steps for Ruben in the state branch's FOR-RUBEN.
- [ ] 5.3 Archive the change.
