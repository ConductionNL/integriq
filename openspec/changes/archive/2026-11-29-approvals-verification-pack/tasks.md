# Tasks: approvals-verification-pack

## 1. Integration test

### Task 1: Suspend → approve → resume through a real rule chain
- **spec_ref**: `openspec/changes/archive/2026-07-15-hitl-approval-rule-action/specs/approval-workflow/spec.md`
- **files**: `tests/Integration/ApprovalRuleChainTest.php`
- **acceptance_criteria**:
  - GIVEN an endpoint with a `before`-phase `approval` rule followed by a later rule WHEN the endpoint is called THEN the response is `202` with a polling URL and an `approval_request` persists the FlowToken snapshot
  - GIVEN that request is approved WHEN `ApprovalsController::approve()` runs THEN `processRules()` resumes at the rule after the approval rule and the chain completes
  - GIVEN that request is rejected THEN the rule's configured `onReject` outcome is applied
- [x] Implement
- [x] Test

## 2. Newman

### Task 2: `/api/approvals*` scenarios in the Postman collection
- **spec_ref**: `openspec/changes/archive/2026-07-15-hitl-approval-rule-action/specs/approval-workflow/spec.md`
- **files**: `tests/postman/` (existing collection)
- **acceptance_criteria**:
  - GIVEN the collection runs against a live instance THEN list, detail, approve and reject succeed for an approver-group member
  - GIVEN a non-member calls approve THEN `403`; GIVEN a missing id THEN `404`; GIVEN a double approve THEN `409`
- [x] Implement
- [x] Test (written, runs in nightly)
  - Run live 28 Nov 2026 on NC 34.0.6 + MariaDB (folders 01 and 17): 27 requests, 33/33 assertions. Two fixes were needed first. The rule fixture now sends `action` (the rule schema requires it; before, the fixture got a 400 and the folder could not start). The non-member request now has cookies disabled: Newman's jar sent the admin session along with the non-member's basic auth, so the request ran as admin and actually approved.

## 3. Playwright

### Task 3: Pending Approvals list + detail
- **spec_ref**: `openspec/changes/archive/2026-07-15-hitl-approval-rule-action/specs/approval-workflow/spec.md`
- **files**: `tests/e2e/spec-coverage/approval-workflow.spec.ts`
- **acceptance_criteria**:
  - GIVEN a pending request WHEN an approver opens the Approvals pages THEN they can approve with a comment and the row leaves the pending list
  - GIVEN a pending request THEN reject with a comment records the rejection
- [x] Implement (written, runs in nightly)
- [x] Test (written, runs in nightly)
  - Written, not run here: `tests/e2e/spec-coverage/approval-workflow.spec.ts` (the list shows two staged pending requests; approve with a comment takes one off the pending list; Reject stays disabled until a comment is typed, and a rejection records the comment, `approverUserId` and `rejectedAt`).
  - Run live 28 Nov 2026 on NC 34.0.6 + MariaDB: 3/3 per project (chromium and regression). Before it could pass, the staged requests became real suspended calls: a bare approval_request without an owning run cannot be decided (the decision service answered 500 and the request stayed pending), so staging one tested nothing. Each request now comes from a GET endpoint carrying one approval rule, called once (202 with the request id). Resuming a GET read of the app's own `source` schema needs no network and writes nothing.

### Task 4: Rule editor `approval` action form
- **spec_ref**: `openspec/changes/archive/2026-07-15-hitl-approval-rule-action/specs/approval-workflow/spec.md`
- **files**: `tests/e2e/spec-coverage/approval-workflow.spec.ts`
- **acceptance_criteria**:
  - GIVEN the rule editor WHEN `approval` is chosen as the action type THEN the approver-group, expiry and onReject/onTimeout fields render and persist on save
- [x] Implement (written, runs in nightly)
- [x] Test (written, runs in nightly)
  - Written, not run here: the same file's rule editor test (picking `approval` shows approver group, time to live, on reject and on timeout; the group and the time to live persist on save as `configuration.approval`).
  - Run live 28 Nov 2026 on NC 34.0.6 + MariaDB: 1/1 per project. The test now follows the current editor: the Create rule dialog takes the type only and says so under Type ("Configure this type with the Open full editor row action"), and the approval fields are on the rule's full editor (RuleDetail), where they are filled and saved. The persisted `configuration.approval` is asserted as before.

## 4. Docs & l10n

### Task 5: Feature documentation + screenshot
- **spec_ref**: `openspec/changes/archive/2026-07-15-hitl-approval-rule-action/specs/approval-workflow/spec.md`
- **files**: `docs/`, `docs/images/`
- **acceptance_criteria**:
  - GIVEN `docs/` THEN a page describes the `approval` rule action, the `requiresApproval` sync gate and the Pending Approvals UI, with one committed screenshot
- [x] Implement
  - `docs/features/approvals.md` covers the rule action, the synchronization gate, the Approvals page, who may decide and the API. The screenshot (`docs/static/screenshots/features/approvals-page.png`) was taken 28 Nov 2026 on Nextcloud 34.0.6 + MariaDB with the seeded requests.
- [x] Test
  - Checked against the running instance. Taking the screenshot showed the status badges unreadable on Nextcloud 34: white text on the light status backgrounds, about 1.2:1 for pending. Both the index and detail pages now use the paired `--color-<status>-text` colours (pending measures #664700 on #FFEEC5 live), pinned by `tests/vitest/approvalBadgeContrast.spec.js`.

### Task 6: l10n catalog entries
- **spec_ref**: `openspec/changes/archive/2026-07-15-hitl-approval-rule-action/specs/approval-workflow/spec.md`
- **files**: `l10n/`
- **acceptance_criteria**:
  - GIVEN the Approvals UI strings THEN `nl_NL` catalog entries exist (or the external localization pipeline demonstrably carries them; record which)
  - Recorded: the catalog carries them. Every `t()` string of the Approvals pages, the change-set panel and `ApprovalForm.vue` has an `nl` entry in `l10n/nl.json` (and the generated `nl.js`); the three outcome labels `ApprovalForm.vue` translates dynamically were the gap and are added.
- [x] Implement
- [x] Test

## Verification
- [x] All tasks checked off
- [x] Manual testing against acceptance criteria
  - 28 Nov 2026, NC 34.0.6 + MariaDB: the Playwright spec 8/8, Newman approvals folder 33/33, and the Approvals page and screenshot checked by hand.
- [x] Code review against spec requirements
  - Reviewed 29 Nov 2026 by a lane other than the one that walked the tasks, requirement by requirement against `openspec/specs/approval-workflow/spec.md`. REQ-001, REQ-003, REQ-005, REQ-006 and REQ-007 hold as specified. Two defects found and fixed in this PR: (1) REQ-002, the notification link was `dashboard#/approvals/{id}`, but the router uses path history and nothing reads the hash, so approve, reject and the plain link all opened the dashboard; it now links the `ui#approvalsId` route (`/apps/integriq/approvals/{id}`), pinned in `ApprovalServiceTest`; (2) the Dutch-and-English requirement, the status badge, the status filter and the onReject, onTimeout and resumeResult values showed the raw enum (`pending`, `dead_letter`); they now go through `src/views/Approvals/approvalLabels.js` (pinned by `tests/vitest/approvalLabels.spec.js` and `approvalsIndexPage.spec.js`), with `nl` entries.
  - Recorded, not changed (the code departs from the spec text on purpose, each documented at the call site): the operations notification goes to the admin-set `connection_alert_group` (fallback `admin`) instead of a fixed `openconnector-ops` group, which exists on no instance (`ConnectionAlertRecipientResolver`); the imperative approver notification is skipped when OpenRegister's shared-task pool already notifies (hitl-on-shared-tasks); a reject with `onReject: dead_letter` ends in status `dead_letter`, which REQ-004 defers to REQ-005 for.

## Tests (company-wide ADR-009)
- [x] All tests pass (`composer test`, `newman run`, Playwright suite)
  - Playwright approval-workflow 8/8 and Newman approvals folder 33/33 live (28 Nov, #4045/#4047). PHPUnit on development a63311cc (28 Nov 2026, after #4063): Tests 11207, 0 errors, 0 failures; exit code 1 only for 4 warnings/6 deprecations, no failing test.
