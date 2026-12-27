# GitHub issues

Keep GitHub issues and dossiq cases in step, in both directions. Everything here is configuration: sources, a synchronization, mappings and OpenRegister flows. Every sync is a flow run you can open and trace.

## What the package holds

| Kind | Name | What it does |
|---|---|---|
| Source | `github-api` | The GitHub REST API with a fine-grained token, plus the organisation webhook. Used by the token route. |
| Synchronization | `github-issues` | The issues of each repository in scope changed since its cursor, read through GitHub's issue search (no pull requests) and paged by the Link header. |
| Mapping | `github-issues-settings` | Your values: repositories, label to case type, user map, status map, bot logins. |
| Mapping | `github-issue-facts`, `github-issue-to-case` | A GitHub issue as the fields of its case. |
| Mapping | `github-merge-sides`, `github-merge-apply` | The three fields the two-way merge compares, and the result written to the case. |
| Mapping | `github-story-to-case` | A story issue's labels as case tags, its sections and task checklist as case properties. |
| Mapping | `github-story-status` | The status a story case moves to when its issue's status label changes (`labelStatuses`, label to status name). |
| Mapping | `github-comment-to-note` | A comment as a case note, with a link back. |
| Mapping | `github-case-changes`, `case-to-github-issue-patch` | A case change as the issue patch. |
| Mapping | `note-to-github-comment` | A public note as an issue comment. |
| Mapping | `case-to-github-issue`, `github-review-outcome`, `github-created-issue`, `github-publish-outcome` | Publishing a case as a new issue. |
| Flow | `github-issues-poll` | Every 15 minutes, the safety net under the webhook. |
| Flow | `github-issue-inbound` | One issue to its case. The poll and the webhook both call it. |
| Flow | `github-webhook` | GitHub's deliveries: issues, labels and comments. |
| Flow | `github-case-outbound` | A case change is written to its issue. |
| Flow | `github-note-outbound` | A public note is posted as a comment. |
| Flow | `github-case-publish` | A ready case becomes a new issue, after a content scrub. |
| Flow | `github-org-webhook-ensure` | Keeps the token route's webhooks registered: one repository hook per synced repository, or the organisation hook when configured. Token route only. |

A change never echoes back. `github-case-outbound` ignores writes made by `github-issue-inbound`. `github-note-outbound` ignores notes filed by `github-webhook`. A comment the app's own bot wrote is not filed as a note again: list the bot's login in `botLogins`.

A field changed on both sides is decided per field. The later change wins, and the conflict lands on the case's audit trail.

## Import the package

1. In integriq, open **Configurations** and choose **Import**.
2. Pick this folder, or the zip of it. Read the preview and confirm.
3. Import your organisation's settings on top of it. That is one mapping with the slug `github-issues-settings`; it replaces the one shipped here.
4. Choose a connection route below and set it up.
5. Open the `github-issues-poll` flow and start a dry run. Open the run: it lists what would be created, updated or left unchanged, and nothing is written.
6. Enable the flows once the dry run looks right.

The flows import disabled, so an import never starts a timer or takes a webhook.

### Settings an organisation fills in

| Key | What to put there |
|---|---|
| `repositories` | The repositories in scope, as `owner/name`, in lower case. |
| `labelCaseTypes` | Label (lower case) to case type uuid. The first matching label wins. |
| `defaultCaseType` | The case type uuid when no label matches. Empty skips such issues. |
| `userMap` | GitHub login (lower case) to Nextcloud user id. |
| `propertyDefinitions` | Property name to property definition uuid, where your case type defines one. |
| `statusMap` | Case status uuid to `{"state": "open" or "closed", "state_reason": ...}`. A status without an entry leaves the issue state alone. |
| `privateOwner` | The owner that a `private:<name>` publish target resolves under. |
| `botLogins` | The logins of the app's own bot, lower case, so its comments are not filed back. |
| `storyLabel` | The label that marks a story issue. Default `story`. |
| `storySections` | Section heading (`## Acceptance criteria`) to case property name. Each section's text lands in that property. |
| `storyTasksSection`, `storyTasksProperty` | The section whose checklist becomes the case's task list, and the property that holds it as JSON (`[{"text": ..., "done": true}]`). Defaults `Tasks` and `taken`. A tick changed in that property on the case is written back into the issue's checklist, matched by item text. |

List the repositories in `repositories` of the `github-issues-settings` mapping. `github-issues-poll` reads the one `github-issues` synchronization once per repository, with the repository as a variable in the search query (`repo:{{ variables.repository }} is:issue`) and as the cursor key, so every repository keeps its own cursor. A new repository starts with a backfill of all its issues, open and closed. Set `backfillClosed` to `false` to backfill only the open ones. GitHub's search answers at most 1,000 issues per query, so a large backfill takes more than one run: each run moves the cursor to the last issue it read. Within a run the poll reads one page at a time, one repository after the other, and hands each issue (with only its repository) to `github-issue-inbound`. After 5 pages (500 issues) or 600 seconds the run pauses and OpenRegister's flow worker goes on with it in a new process, from the repository and page it reached, so a run over many repositories fits in a 512 MB PHP process. The number of pages per slice is the `pollPagesPerSlice` setting of the `github-issues-settings` mapping, 5 by default (also when an organisation's overlay leaves it out); lower it when a slice runs short of memory. Each repository's cursor moves only when the whole run completes.

## Two ways to connect

Both routes are configuration only. Pick one per instance.

### The GitHub App (recommended)

Use the App unless you cannot install one. It gives:

- a bot identity, so comments and edits show as the app and not as a colleague;
- short-lived installation tokens, minted per call and never stored;
- installation per repository, so the app reads only what you grant;
- higher rate limits than a personal token.

Set it up:

1. Import the `github-app` package (`configurations/github-app/`). Its `webhookFlow` is already `github-webhook`, so GitHub sends the App's deliveries to that flow's address and no separate webhook is needed. When that flow does not exist, the App is created without a webhook.
2. Start the registration from the source. GitHub creates the App and sends you back. integriq stores the App id, private key and webhook secret in one broker credential.
3. Install the App on the repositories in `repositories`. Once integriq records the installation, every flow step that names `github-api` calls through the App source instead: `github-api` declares `preferSource` (`github-app`, connected when `registration.state.installed` is set). Until then the steps keep using the token, so the two routes stay alternatives. The `github-org-webhook-ensure` flow then removes the token route's repository hooks, because the App receives the deliveries itself.
4. Nothing to edit in the `github-webhook` flow: its trigger verifies with `github-issues-webhook-secret` (plain) and, as `verification.alternatives`, with the App credential `github-app` (`secretSelector: jsonMember:webhookSecret`). Alternatives need OpenRegister with webhook verification alternatives; an older OpenRegister ignores them, and then you set `credentialRef` to `github-app` and `secretSelector` to `jsonMember:webhookSecret` by hand.

Tokens come from the signed JWT exchange on the source. Nothing secret is written to the source or the package.

### A fine-grained token and repository webhooks

Use this when your organisation does not allow GitHub Apps.

1. Create a fine-grained personal access token with read and write access to issues, and read and write access to webhooks, on the repositories in scope (repository permissions Issues and Webhooks). A classic token (`ghp_`) is refused.
2. Register it with the credential broker as `github-issues-token`, provider generic-bearer. The broker only hands the token to the source, which sends it in the package's own `Authorization: Bearer` header. Register it for the organisation, not as a personal credential: polls, webhooks and `occ` runs have no session, and a personal credential is refused there.
3. Register a webhook secret of your choice as `github-issues-webhook-secret`, provider generic-apikey, also for the organisation.
4. On the `github-api` source, set `configuration.webhook.variables.organisation` to your organisation's login and list the synced repositories (`owner/name`, the same list as `repositories` in `github-issues-settings`) in `configuration.webhook.variables.repositories`. Do this before you test the source: its second probe step reads `/orgs/<organisation>`, and while the setting is empty the test stops at that step and names the setting.
5. Press **Register webhook** on the source, or run `github-org-webhook-ensure`. It creates one hook per repository with `POST /repos/{owner}/{name}/hooks` (`registration.perValue: variables.repositories`), points each at the `github-webhook` flow and keeps their ids on the source. A repository added to the list gets a hook on the next pass; removing the source, emptying the list or disabling the flow deletes the hooks again. With an empty list nothing is registered and the answer is `no-targets`.
6. Keep `secretSelector` on `plain` in the `github-webhook` trigger.
7. Every trigger ships with an empty `runAs`. Set it to the account the sync writes as before you enable the flows.

Without the Webhooks permission on a listed repository GitHub answers 403, and the registration says so. Comments and edits show as the token's owner.

#### An organisation hook instead

One hook for the whole organisation needs the token's Organization permission "Webhooks: Read and write" (a classic token: `admin:org_hook`) and an account that may manage the organisation's hooks (an owner). Configure it explicitly in your overlay: remove `perValue`, set the `create` path to `/orgs/{{ variables.organisation }}/hooks`, the `read` and `delete` paths to `/orgs/{{ variables.organisation }}/hooks/{{ id }}` and `fingerprint` to `["hookUrl", "variables.organisation"]`.

## Next step

Open `github-issues-poll`, run it as a dry run and check the counts against the issues you expect.

## Run-as user of the flows

The package ships its triggers with an empty `runAs`. Importing it sets each empty `runAs` to the administrator doing the import, so `github-webhook` and the other flows can be published; the runs then act with that user's rights. Set `runAs` on a draft by hand to use another user, or after a command line import, which has no signed-in user.
