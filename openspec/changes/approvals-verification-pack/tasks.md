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

### Task 4: Rule editor `approval` action form
- **spec_ref**: `openspec/changes/archive/2026-07-15-hitl-approval-rule-action/specs/approval-workflow/spec.md`
- **files**: `tests/e2e/spec-coverage/approval-workflow.spec.ts`
- **acceptance_criteria**:
  - GIVEN the rule editor WHEN `approval` is chosen as the action type THEN the approver-group, expiry and onReject/onTimeout fields render and persist on save
- [x] Implement (written, runs in nightly)
- [x] Test (written, runs in nightly)
  - Written, not run here: the same file's rule editor test (picking `approval` shows approver group, time to live, on reject and on timeout; the group and the time to live persist on save as `configuration.approval`).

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
- [ ] Manual testing against acceptance criteria
- [ ] Code review against spec requirements

## Tests (company-wide ADR-009)
- [ ] All tests pass (`composer test`, `newman run`, Playwright suite)
