---
kind: code
depends_on: []
---

# Proposal: issue-tracker-sync

## Summary

Issues in an issue tracker and cases in a case system stay in sync in both directions. GitHub is the first tracker adapter, and a dossiq case of a configured case type is the first case target. GitLab and Jira adapters can follow without changing the sync.

## Why

- Teams track work in GitHub issues, while hours, client context and follow-up hang off a case in dossiq. Today someone copies each issue by hand, and the two drift apart.
- dossiq already ships a configuration-only Issue case type with an external key field (package `conduction-issues`). Nothing fills it.
- integriq already verifies GitHub webhook signatures (REQ-WHS-003, scheme `github`) and pages GitHub's API with a rate-limit backoff (`SynchronizationService`, used by the publiccode harvest). The sync reuses both.

## What integriq already has

- Inbound webhook verification with the `github` scheme (REQ-WHS-003, `lib/Service/WebhookSignatureService.php`).
- Paged, rate-limited GitHub calls (`lib/Service/SynchronizationService.php`).
- Incremental sync with a cursor that only advances after a complete fetch (REQ-016, REQ-017).
- Test runs that make no writes (REQ-011).
- Brokered credentials in OpenRegister's credential broker (REQ-SBC-002).

## What Changes

- **Issue-tracker sync configuration**: an `issueTrackerSync` object names the adapter (`github`), the repositories in scope, the label to case type map, the user map and a dry-run switch.
- **Inbound**: a GitHub webhook endpoint for `issues`, `issue_comment` and `label` events, with polling as the fallback and for the first backfill. It creates or updates the case.
- **Outbound**: a change to the case's status, title, body, labels or notes writes back to the issue.
- **Conflict rule**: last write wins per field. The losing value goes into the case's audit trail.
- **Loop prevention**: the remote `updated_at`, a content hash per field and the delivery id keep the sync from answering its own writes.
- **Auth**: a GitHub App installation token from the credential broker, never a personal token, inside a request budget.
- **Admin screen**: a drawn board on identity.conduction.nl/screens comes first; the screen follows in its own PR.

The dossiq side needs no code: the Issue case type in package `conduction-issues` gains the fields the sync fills (repository, issue number, remote state, labels, assignees, milestone). That delta is a dossiq change of its own, `issue-case-tracker-fields`.

## Capabilities

### New Capabilities

- `issue-tracker-sync`: two-way sync between issue-tracker issues and cases, with GitHub as the first adapter.

### Modified Capabilities

None. The sync uses webhook-signing (REQ-WHS-003) and the synchronization engine (REQ-011, REQ-016, REQ-017) as they are.

## Impact

- New service area `lib/Service/IssueTrackerSync/` (adapter interface, GitHub adapter, inbound handler, outbound writer, field reconciler).
- A new webhook endpoint and a background job for polling.
- No new database tables: configuration, field hashes and the delivery log are OpenRegister objects (ADR-001, ADR-022).
- Every GitHub call shares the organisation's one 5,000 per hour quota, so the sync budgets its calls.

## Out of scope

- Hours: they live in humaniq and hang off the case.
- GitLab and Jira adapters.
- Attachments: links only, never copied.
