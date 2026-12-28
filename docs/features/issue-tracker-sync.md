# Issue tracker sync

## Overview

An issue in a GitHub repository and a dossiq case can describe the same piece
of work. The issue tracker sync keeps the two in step, in both directions:

- **Inbound.** A GitHub webhook (issues, issue comments, labels) creates or
  updates the case. A poll every 15 minutes catches missed events and runs the
  first backfill.
- **Outbound.** A change to the case title, description, status or labels, and
  a case note marked `public`, is written back to the issue.

GitHub is the first tracker. The sync talks to it through one adapter
(`IssueTrackerAdapter`), so a GitLab or Jira adapter can follow without
changing the rest.

Spec: `openspec/changes/archive/2026-12-20-issue-tracker-sync/`.

## What lands on the case

The case is found again by its external reference, `github:owner/name#n`. The
issue's title and body become the case title and description. The tracker
fields are entries in the case's `properties`, named after the property
definitions of dossiq's `conduction-issues` package:

| Property | From the issue |
|---|---|
| `externeSleutel` | `github:owner/name#n` |
| `repository` | `owner/name` |
| `issueNummer` | the issue number |
| `issueUrl` | the issue's web address |
| `trackerStatus` | `open` or `gesloten` |
| `labels` | the label names |
| `toegewezen` | the assignees, as Nextcloud users where the user map knows them |
| `mijlpaal` | the milestone title |

The case's own property entries are kept. An issue comment becomes a case note,
filed as the mapped Nextcloud user of its author, or as the webhook's account
with the GitHub login named in the note.

## What goes back to GitHub

A save of a case in scope compares the old and new version in memory and
defers the GitHub call to a background job, which runs as the user who saved.
It sends one `PATCH` with the changed title, body, labels and, through
`statusMap`, the issue state. A case status without a mapping leaves the issue
state alone and is logged.

Only a case note with visibility `public` becomes an issue comment. A note is
`internal` by default and stays in the case, so nothing written for colleagues
reaches a repository that may be public.

## Conflicts and loops

For each issue the sync keeps the SHA-256 of the title, body and labels it last
synced (app config `issue_sync_state_<hash of the reference>`).

- When only one side changed a field, that side is copied to the other.
- When both changed it, the later change wins: the issue's `updated_at`
  against the case's `updated`. The losing value is written to the case's audit
  trail as an `issue-sync.conflict` entry with the field, both values and both
  times. It is never dropped silently.
- An outbound write records its hashes before it calls GitHub, so the webhook
  that echoes it back changes nothing on the case and starts no new write.
- A save made by the inbound sync is never written back.
- A repeated `X-GitHub-Delivery` id is answered `duplicate` and ignored for a
  week.

## Configuration

Administrators configure the sync in the admin settings, tab **Connections**,
section **Issue sync** (`/settings/admin/integriq#connections`). It has the
content of board `integriq/IqIssueTrackerSync` on
identity.conduction.nl/screens and also shows the journal (below).

All settings are one JSON value in the app config key `issue_tracker_sync`:

```bash
occ config:app:set integriq issue_tracker_sync --value='{
  "adapter": "github",
  "repositories": ["example-org/example-repo"],
  "labelCaseTypes": {"bug": "<case type uuid>"},
  "defaultCaseType": "<case type uuid>",
  "userMap": {"octocat": "alice", "alice@example.org": "alice"},
  "statusMap": {
    "Afgehandeld": {"state": "closed", "state_reason": "completed"},
    "Vervallen": {"state": "closed", "state_reason": "not_planned"},
    "In behandeling": {"state": "open"}
  },
  "credentialId": "<credential broker id>",
  "dryRun": true,
  "backfillClosed": false
}'
```

| Key | Meaning | Default |
|---|---|---|
| `adapter` | The tracker. Only `github` today. | `github` |
| `repositories` | The repositories that sync, `owner/name`. Anything else is ignored. | none |
| `labelCaseTypes` | Label to case type uuid. The first label of an issue with a mapping wins. | none |
| `defaultCaseType` | Case type for an issue with no mapped label. Without it such an issue is skipped. | none |
| `userMap` | GitHub login or e-mail address to Nextcloud user id. | none |
| `statusMap` | Case status to issue `state` (`open`, `closed`) and optional `state_reason` (`completed`, `not_planned`, `reopened`). | none |
| `credentialId` | The credential broker entry that holds the GitHub App (see below). Without it the poll job logs why and makes no call. | none |
| `dryRun` | Compute and log every planned write, write nothing, keep no cursor. | `false` |
| `backfillClosed` | On a repository's first poll, backfill closed issues too, not only open ones. | `false` |
| `inboundStatusMap` | Per case type uuid, `label:<name>` or `state:open` / `state:closed` to the case status an incoming issue lands in. The first mapped label wins, else the state. Written on a case's first sync, and later only when the issue's state or mapped label changed, so a status a handler sets in the case is kept. | none |
| `register`, `schema` | Where the cases live. | `dossiq`, `case` |
| `propertyDefinitions` | Tracker property name to the id of its property definition, added to each entry. | none |

### Importing issues as conduction-issues cases

The `github-issues` configuration package does the same with flows: put the same `inboundStatusMap` in its `github-issues-settings` mapping (or your overlay of it), and the inbound flow moves the case through dossiq's status step (`github-story-status`).

To import a repository's existing issues as cases of dossiq's `conduction-issues`
package, map the labels onto its case types, land each issue in a status, and
let the first poll backfill closed issues too. Case type uuids are per
instance; read them from dossiq.

```json
{
  "repositories": ["example-org/example-repo"],
  "labelCaseTypes": {
    "epic": "<conduction-epic uuid>",
    "beheermelding": "<conduction-beheermelding uuid>",
    "partnerbesluit": "<conduction-partnerbesluit uuid>",
    "iso-registratie": "<conduction-iso-registratie uuid>"
  },
  "defaultCaseType": "<conduction-issue uuid>",
  "inboundStatusMap": {
    "<conduction-issue uuid>": {"label:in-review": "In review", "state:open": "Nieuw", "state:closed": "Gesloten"},
    "<conduction-epic uuid>": {"state:closed": "<the epic's final status>"}
  },
  "backfillClosed": true,
  "dryRun": true
}
```

Run it once with `dryRun` to read the planned writes in the journal, then
switch `dryRun` off. A second run matches each issue on `externeSleutel` and
updates its case instead of making a new one.

Administrators can also read and write it over the API:
`GET /index.php/apps/integriq/api/issue-tracker/settings` answers the stored
configuration and the journal (below); `PUT` on the same path with
`{"configuration": {...}}` stores it, keeping only the keys in the table.

Poll cursors are kept per repository in the app config key
`issue_tracker_sync_cursors`. Delete a repository's entry to backfill it again.

## Authentication

The sync authenticates as a **GitHub App installation**, never with a personal
access token: it refuses one without echoing it. For each run it signs an App
JWT with the App's private key, exchanges it for an installation token and
keeps that token in memory only.

The App is set up once as a shared **GitHub App connection**: every click in
GitHub, the permissions and events this sync needs (Issues read and write,
Metadata read; the Issues, Issue comment and Label events), the webhook URL
and secret, where each value goes, the connection test and rotating the key
are in [Connect GitHub with a GitHub App](github-app-connection.md). Put the
connection's credential id in the configuration as `credentialId`, or in the
field **GitHub App credential** on the Connections tab.

## Journal

The app config key `issue_tracker_sync_journal` keeps what the admin screen
shows: the last poll run with, per repository, its result, how many issues it
fetched and how many were created, updated, skipped or planned; the latest 20
conflicts with both values; and each GitHub login no user maps, with when it
was last seen. Add such a login to `userMap` to file its notes and
assignments under the right user.

## Request budget

All callers of one GitHub App share its hourly quota. The sync checks the
remaining requests before every page and every write, and stops a run when
fewer than 500 remain. It picks up after `X-RateLimit-Reset`. Because the
cursor only moves past issues that were applied, a run that stops part way
loses nothing.

## First run

1. Configure with `"dryRun": true`.
2. Wait for the poll job (every 15 minutes) or send a test delivery from the
   App's settings page. The Nextcloud log shows every planned case write and
   GitHub write; nothing is written and no cursor is kept.
3. When the plan looks right, set `"dryRun": false`.

## Publishing a case as a new issue

The sync above only writes to issues that already exist. An administrator can
also publish a case that has no issue yet, for example an Issue case loaded
from Jira, with **Publish to GitHub**: a bulk action on dossiq's Cases list, or
`POST /apps/integriq/api/issue-tracker/publish` with `{"caseIds": [...]}` (at
most 100 per call, admin only; `429` when the request budget is paused).

A case is published when:

- its `publishTarget` is `<owner>/<repo>`, or `private:<repo>`, which resolves
  to the configuration key `privateOwner` (`"privateOwner": "example-org"`).
  `archive` is never published;
- its `publicatieStatus` is `klaar`;
- it has no issue yet. A case that is already linked is never published twice.

Anything else comes back as `skipped` with a reason, so a mixed selection is
safe. The issue gets the case's title, its description with the case's
**public** notes folded in (oldest first, internal notes never), the mapped
labels and a footer with the external key (`Imported from WOO-589.`). The case
then carries `issueNummer`, `issueUrl`, `publicatieStatus` `gepubliceerd` and
the sync's reference, and the two-way sync applies from then on. The issue's
own `issues.opened` webhook can arrive before that link is saved; the sync
records the case the moment GitHub answers, so it never becomes a second case.

With `"dryRun": true` every case comes back as `planned` and nothing is sent or
written.

Every case the publisher writes also gets one tag `publicatie:<status>`
(`publicatie:review-nodig` or `publicatie:gepubliceerd`), replacing an earlier
`publicatie:` tag and keeping the case's other tags. The publish fields live in
the case's property entries, which a list filter cannot reach; the tag can. The
Cases page in dossiq has two default views on it, *Ready to publish*
(`publicatie:klaar`) and *Publication needs review*
(`publicatie:review-nodig`). A reviewer who sets `publicatieStatus` to `klaar` by
hand sets the tag `publicatie:klaar` with it.

### The outbound content guard

Every title and body passes the outbound content guard before anything leaves
the instance. It looks for:

- secrets: provider tokens, password assignments, connection strings,
  Basic-auth URLs, JWTs and high-entropy tokens;
- key material: PEM, SSH and DER keys and certificates;
- personal data: BSN (with the 11-proef), IBAN (with mod-97), e-mail, phone,
  postcode with house number and birthdate;
- the denylist: client and person names an administrator keeps as objects of
  schema `outbound_denylist_entry` in the integriq register (`name`, `type`
  `client_name` or `person_name`, `active`, `note`). Names are matched whole
  word and case-insensitive; they live in the register, never in code.

On a hit nothing is sent. Each match is replaced with `[REDACTED:<type>]`, the
redacted title and body are stored on the case as `publicatieVoorstel`, and
the case goes to `review-nodig`. A reviewer reads the proposal, edits it if
needed and sets `publicatieGoedgekeurd`; the next publish sends that approved
version as it is. The guard logs only the type of each hit and a fingerprint
keyed to this instance, never the matched value.

### Testing a publish against a mock of GitHub

Tests never publish to a real repository. `tests/mocks/github/server.py`
answers the App's token call and `POST /repos/{owner}/{repo}/issues` in
GitHub's shapes and only records what it received. The test-only system value
`integriq.github_api_base_override` (set in `config.php` or with
`occ config:system:set`, never in the web interface) points the adapter at it.
It is honoured for a loopback host only (`localhost`, `127.0.0.1`, `::1`); any
other value is ignored with a warning, so the App's installation token cannot
be sent to another machine through it. See `tests/mocks/github/README.md`.

## Not yet there

- Assignees, milestone and comments flow from GitHub to the case only.
