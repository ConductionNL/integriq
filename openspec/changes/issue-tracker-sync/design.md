# Design: issue-tracker-sync

## Context

A GitHub issue and a dossiq case describe the same piece of work. Either side may change at any moment, and GitHub sends webhooks for every change, including the ones integriq makes itself.

## Decisions

### D1. One adapter interface, GitHub first

`IssueTrackerAdapter` has five verbs: `listChangedSince(cursor)`, `get(ref)`, `update(ref, fields)`, `addComment(ref, text)` and `parseEvent(headers, body)`. `GitHubIssueAdapter` implements them over the REST API (`/repos/{owner}/{repo}/issues`, `/issues/{n}/comments`, `/issues/{n}/labels`). A GitLab or Jira adapter implements the same five verbs. Nothing outside the adapter knows GitHub's payload shape.

### D2. Field-level reconciliation

The sync tracks these fields: title, body, state, labels, assignees, milestone and comments. For each case and field it stores the last synced value's SHA-256 and the time of the change that produced it, in an OpenRegister object `issueSyncState` keyed on `(adapter, repository, issueNumber)`.

  As built (19 Dec 2026): the hashes live in one lazy app-config entry per issue reference (`issue_sync_state_<sha1 of github:owner/name#n>`, a JSON map field to hash), not in an OpenRegister object. They are sync bookkeeping, never shown or searched, and an app-config entry needs no schema, no RBAC and no extra object write per event. The change time of the case side is the case object's `updated`; the issue side is the issue's `updated_at`. The synced fields are title, body and labels: state has no inbound counterpart on the case (the issue state lands in the `trackerStatus` property, not the case status), and assignees, milestone and comments only flow one way.

- A side changed a field when its current hash differs from the stored hash.
- Only one side changed: copy it to the other side.
- Both changed: the later change wins (the remote `updated_at` against the case's audit trail time). The losing value is written to the case's audit trail as an `issue-sync.conflict` entry with the field, both values and both times. It is never dropped silently.

### D3. Loop prevention

- Each outbound write records the hashes it wrote before the call returns. A webhook that brings exactly those hashes is an echo and changes nothing.
- Webhook deliveries are logged by `X-GitHub-Delivery`; a repeated delivery id is ignored.
- Events whose sender is the GitHub App's own bot account are ignored after the hash check.

### D4. Auth and budget

The GitHub App's private key and installation id live in OpenRegister's credential broker. integriq mints an installation token (`POST /app/installations/{id}/access_tokens`) for each run and never stores it. The App needs `issues: write` and `metadata: read`, plus a webhook secret. The sync stops a run when `X-RateLimit-Remaining` falls under a configurable floor (default 500), so other sessions keep their share of the quota, and resumes after `X-RateLimit-Reset`.

### D5. Status mapping

`state` maps through configuration: `open` becomes the case type's first open status, and `closed` with `state_reason: completed` or `not_planned` maps to the configured end statuses. A case status that has no mapping does not change the issue state, and the sync logs it.

### D6. Dry run

With `dryRun: true` both directions compute their changes and write them to the run log as planned writes. They call neither the case system nor GitHub to write (REQ-011).

### D7. Polling

`IssueTrackerPollJob` runs every 15 minutes, one run at a time. For each repository in scope it lists the issues changed since that repository's cursor (app config `issue_tracker_sync_cursors`), oldest change first, and applies each through the webhook's own case write. The cursor moves to the newest `updated_at` applied, so a run that stops part way loses nothing. A repository without a cursor gets its first backfill: open issues, or every issue through the adapter's `listAll` verb when `backfillClosed` is set. The App credential is the broker credential named by `credentialId` in the configuration: a JSON object with `appId`, `installationId` and `privateKeyPem`. Without one the job logs why and makes no call. A budget pause ends the whole run, because every repository draws on the same quota.

### D8. Which case notes leave the case

OpenRegister gives every note a visibility: `internal` (the default, "behind the counter") or `public`. Only a note the case worker set to `public` becomes an issue comment. An `internal` note stays in the case, so the scenario "An internal note stays in the case" holds without a new flag, and nothing written for colleagues reaches a repository that may be public. The note's text is read in the deferred job, not in the listener, so saving a note does no extra read.

## Risks

- **Clock skew** between GitHub and Nextcloud could pick the wrong winner. Mitigation: compare GitHub's `updated_at` against the audit trail time of the case change, both in UTC, and keep the loser in history so nothing is lost.
- **Quota**: a backfill of a large repository is expensive. Mitigation: a conditional request with an ETag per page, and the budget floor in D4.
