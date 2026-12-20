# Tasks: case-publish-to-github

## 1. Outbound content guard (integriq)

- [x] 1.1 Detectors for secrets, key material and personal data, ported from jira-migration `scrubber/` and `classifier/` with their tests (REQ-OCG-001, REQ-OCG-002, REQ-OCG-004). Verify: PHPUnit `tests/Unit/Service/OutboundContentGuard/OutboundContentGuardTest.php`.
- [x] 1.2 Denylist in the integriq register (`outbound_denylist_entry`) and `RegisterDenylistSource` (REQ-OCG-003). Verify: PHPUnit.
- [x] 1.3 Redaction, verdict and value-free logging with instance-keyed fingerprints (REQ-OCG-005). Verify: PHPUnit.

## 2. Publish (integriq)

- [ ] 2.1 `CasePublisher`: select, build, guard, create the issue, link the case; idempotent; dry run (REQ-ITS-010). Verify: PHPUnit against a recorded GitHub API.
  - Publisher half done 20 Dec 2026: `PublishCandidate` (a case in a layout-free shape; skip reasons: already linked, no target, `archive`, not ready; `private:<repo>` resolves to the new `privateOwner` configuration key) and `CasePublisher` (guard title and body, the notes folded into a `<details>` block, a footer with the external key; on a hit the redacted proposal and findings, no call; an approved version as it is; `POST /repos/{owner}/{repo}/issues` through the adapter's new `create` verb and the request budget; the sync hashes recorded under the new reference; a dry run plans only). `tests/Unit/Service/IssueTrackerSync/CasePublisherTest.php`. `PublishCaseMapper` (same day) reads a dossiq Issue case into a `PublishCandidate` (`publicatieStatus` `klaar` is ready; `publicatieVoorstel` with `publicatieGoedgekeurd` is the approved version) and turns an outcome into case fields (`gepubliceerd` with repository, issueNummer, issueUrl, trackerStatus and the external reference; or `review-nodig` with the proposal and the approval reset), keeping the case's own entries (`PublishCaseMapperTest`, 5). `CasePublishRunner` (same day): the bulk entry point for the action; loads each case without RBAC, publishes, saves the outcome's fields through `IssueCaseStore::save` (marked inbound, so the write-back listener does not answer it), saves nothing in a dry run; `CasePublisherTest::testTheRunnerDoesNothingWithoutAnAdapter`. End to end: `CasePublisherTest::testTheRunnerPublishesAReadyCaseWithTheAppToken` (generated App key, installation token, one `POST` for the ready case with the token, the link saved; the case with a BSN saved as `review-nodig` with `[REDACTED:bsn]` and nothing sent). Public notes (20 Dec, later): the runner reads the case's notes through OpenRegister's `NoteReaderInterface` and folds the public ones, oldest first, into the body; an internal note never leaves the instance (first page, 50 notes). Verify: `CasePublisherTest::testTheRunnerPublishesAReadyCaseWithTheAppToken`.
- [x] 2.4 The `issues.opened` webhook of a just-published issue must not create a second case: the inbound leg finds the case by the reference only once the publisher's save has landed. Link the case before or atomically with the create (e.g. a pending-reference marker the inbound leg checks), with a test that replays the webhook between create and save.
  - Done 20 Dec 2026: `CasePublisher` records the new issue's case (`IssueSyncState::recordPublishedCase`, app config `issue_sync_published_case_<sha1>`) the moment GitHub answers the create; `InboundIssueSync::applyIssue` skips an issue with no linked case but a recorded one, carrying that case id (so a comment still lands on it as a note). `InboundIssueSyncTest::testTheWebhookOfAJustPublishedIssueCreatesNoSecondCase`, `testAnotherIssueIsNotHeldByAPublishedOne`, and the record asserted in `CasePublisherTest::testAReadyCaseBecomesALinkedIssue`. The window left is between GitHub's answer and one app-config write.
- [ ] 2.2 Flow action "Publish to GitHub" with bulk support, admin only. Verify: Newman against recorded GitHub fixtures; never a real ConductionNL repository.
  - API half done 20 Dec 2026: `POST /api/issue-tracker/publish` (`IssueTrackerPublishController`, `#[AuthorizedAdminSetting]`, body `caseIds`, at most 100; 400 for a bad list, 429 when the request budget pauses) over `CasePublishRunner`; documented in `openapi.json`; `IssueTrackerPublishControllerTest` (3) and Newman IT.16/IT.17 (input checks; no GitHub call). The dossiq action is ConductionNL/dossiq#10092 (bulk action Publish to GitHub, 20 Dec). Open:, and a Newman run with a recorded GitHub fixture behind a mock host.
- [ ] 2.3 Playwright for the action.

## 3. dossiq

- [ ] 3.1 `publishTarget`, `publicatieStatus` (nog-niet, klaar, review-nodig, gepubliceerd), `publicatieVoorstel` and `publicatieGoedgekeurd` on the `conduction-issues` package; the action and a filter view. Verify: `openspec validate --strict` in dossiq and the package import test.
  - Fields done 20 Dec 2026: ConductionNL/dossiq#10092 (change `issue-case-publish-fields`, `ConductionIssuesPackageTest::testDeclaresPublishFields`). Publishing is a field, not a workflow status. Action done 20 Dec 2026 on the same PR: bulk action Publish to GitHub on the Cases index, calling `POST /api/issue-tracker/publish` (vitest `casePublish.spec.js`). Filter view done 20 Dec 2026 (option A): `PublishCaseMapper::fieldsFor` writes one `publicatie:<status>` tag on every case it changes (`PublishCaseMapper::tagged`, `PublishCaseMapperTest::testThePublicationTagMirrorsTheStatus`), and dossiq#10092 adds the default views `ready-to-publish` and `publication-needs-review` on that tag.

## 4. jira-migration

- [x] 4.1 The issues pipeline fills `publishTarget` from `reports/routing-manifest.csv` (open work-tracking issues to their repo, Conduction-internal ones to `private:<repo>`, closed ones to `archive`). Verify: its Python tests.
  - Proposals done 20 Dec 2026: ConductionNL/jira-migration#7, `python3 -m writer.publish_target` (931 public, 673 private, 7,370 archive on the current manifest; 25 tests). Load done 20 Dec 2026 on the same PR: `python3 -m importer cases --project KEY [--apply]` writes one dossiq Issue case per Jira issue with the proposal as `publishTarget`, `publicatieStatus` `nog-niet` and the tag `publicatie:nog-niet` (`importer/tests/test_pipeline_cases.py`, 5; full suite 440 OK).

## 5. Close out

- [x] 5.1 Admin docs (`docs/features/issue-tracker-sync.md`, a section on publishing and the guard).
- [ ] 5.2 Archive the change.
