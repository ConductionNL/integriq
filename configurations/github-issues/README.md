# GitHub issues

Keep GitHub issues and dossiq cases in step, in both directions. Everything here is configuration: sources, a synchronization, mappings and OpenRegister flows. Every sync is a flow run you can open and trace.

## What the package holds

| Kind | Name | What it does |
|---|---|---|
| Source | `github-api` | The GitHub REST API with a fine-grained token, plus the organisation webhook. Used by the token route. |
| Synchronization | `github-issues` | The issues of each repository in scope changed since its cursor, read through GitHub's issue search (no pull requests) and paged by the Link header. |
| Mapping | `github-issues-settings` | Your values: repositories, label to case type, user map, status map, bot logins. |
| Mapping | `github-issue-facts`, `github-issue-to-case` | A GitHub issue as the fields of its case: the first mapped assignee, the labels as tags, the open and close dates, the milestone's due date and the result. |
| Mapping | `github-initiator-role`, `github-issue-to-result` | The issue's mapped author as the case's initiator role, and a closed issue's result. |
| Mapping | `github-merge-sides`, `github-merge-apply` | The three fields the two-way merge compares, and the result written to the case. |
| Mapping | `github-story-to-case` | A story issue's sections and task checklist as case properties. |
| Mapping | `github-story-status` | The status a story case moves to when its issue's status label changes (`labelStatuses`, label to status name), and the status an imported issue lands in (`inboundStatusMap`: per case type uuid, `label:<name>` or `state:open` / `state:closed` to a status name; the first mapped label wins, else the state; a stored case moves only when its issue's mapped label or state changed since the last sync, so a handler's move is kept). A story label's status wins over the map. |
| Mapping | `github-comment-to-note` | A comment as a case note with its own time; the login and the link back travel as the note's source and metadata, not in its text. |
| Mapping | `github-case-changes`, `case-to-github-issue-patch` | A case change as the issue patch. |
| Mapping | `note-to-github-comment` | A public note as an issue comment. |
| Mapping | `case-to-github-issue`, `github-review-outcome`, `github-created-issue`, `github-publish-outcome` | Publishing a case as a new issue. |
| Flow, mappings | `github-issue-planning`, `github-issue-plan-facts`, `github-issue-plan-objects`, `github-issue-to-planninq-task` | With `planning.enabled`: the issue's milestone as a planninq release and the issue as a planninq task linked to its case. |
| Synchronization | `github-planning-tasks` | The contracts of those tasks: issue reference and `owner/repo#n` to task. Reads nothing itself. |
| Flow | `github-issues-poll` | Every 15 minutes, the safety net under the webhook. |
| Flow | `github-issue-inbound` | One issue to its case, its initiator, its result and, on the poll, its comments. The poll and the webhook both call it. |
| Flow | `github-webhook` | GitHub's deliveries: issues, labels and comments. |
| Flow | `github-case-outbound` | A case change is written to its issue. |
| Flow | `github-note-outbound` | A public note is posted as a comment. |
| Flow | `github-case-publish` | A ready case becomes a new issue, after a content scrub. |
| Flow | `github-org-webhook-ensure` | Keeps the token route's webhooks registered: one repository hook per synced repository, or the organisation hook when configured. Token route only. |

A change never echoes back. Every outbound trigger (`github-case-outbound`, `github-case-publish`, `github-note-outbound`) lists, in `ignoreWritesFrom`, every flow of this package that writes the object it watches, so a write by `github-issue-inbound`, `github-webhook` or another outbound flow does not start it. A comment the app's own bot wrote is not filed as a note again: list the bot's login in `botLogins`.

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

Conduction's values (label to Bug, Wens, Vraag or Taak, and the property definitions of each) are in `examples/conduction-issues/github-issues-settings.json`: `bug`, `enhancement`, `question` and `story` route to their case type and any other issue lands on Issue through `defaultCaseType`. `IssueKindsAsCaseTypesTest` runs them through the mappings. The ids come from dossiq's `conduction-issues` package.

| Key | What to put there |
|---|---|
| `repositories` | The repositories in scope, as `owner/name`, in lower case. |
| `labelCaseTypes` | Label (lower case) to case type uuid. The first matching label wins. |
| `defaultCaseType` | The case type uuid when no label matches. Empty skips such issues. |
| `userMap` | GitHub login (lower case) to Nextcloud user id. The first mapped assignee is the case's assignee; a case whose issue has no mapped assignee is unassigned. A login without an entry is reported and never written as a user. |
| `unassignedOwner` | The account that owns a case nobody is assigned to. The package ships `integriq-sync`, the service account integriq creates. Empty keeps the run identity (the trigger's `runAs`). `jira-tempo-settings` uses the same name. |
| `planning` | `enabled` (default `false`) plans every issue in planninq: `projects` maps a repository (`owner/name`, lower case) to a planninq project key, `*` for every repository, and a repository without an entry is not planned. A project with that key is used as it is, else one is created (`projectStatus`, default `active`). The milestone becomes a release (title, description, `due_on` as release date, closed is released), the issue a task (`taskStatus` per `open`, `closed`, `not_planned`) in that release, and the case gets no `mijlpaal` property. Install planninq first and publish `github-issue-planning`. A closed milestone stays planned in planninq until planninq accepts an import as such (ConductionNL/planninq#1910). |
| `propertyDefinitions` | Per case type uuid, property name to property definition uuid (`{"<case type>": {"trackerStatus": "<uuid>"}}`). A flat name to uuid map still works and applies to every case type. |
| `resultTypes` | Per case type uuid, a closed issue's state reason (`completed`, `not_planned`) to the result type uuid. A closed issue without a reason counts as `completed`. Without an entry no result is written. |
| `statusMap` | Case status uuid to `{"state": "open" or "closed", "state_reason": ...}`. A status without an entry leaves the issue state alone. |
| `privateOwner` | The owner that a `private:<name>` publish target resolves under. |
| `botLogins` | The logins of the app's own bot, lower case, so its comments are not filed back. |
| `pollComments` | `true` (default): the poll files the comments of every changed issue that has any as notes. `false` leaves comments to the webhook. |
| `storyLabel` | The label that marks a story issue. Default `story`. |
| `storySections` | Section heading (`## Acceptance criteria`) to case property name. Each section's text lands in that property. |
| `storyTasksSection`, `storyTasksProperty` | The section whose checklist becomes the case's task list, and the property that holds it as JSON (`[{"text": ..., "done": true}]`). Defaults `Tasks` and `taken`. A tick changed in that property on the case is written back into the issue's checklist, matched by item text. |

### What a case gets from its issue

| Case field | From the issue |
|---|---|
| `assignee` | The first assignee `userMap` maps; empty when none does. The case is owned by that user, else by `unassignedOwner`, else by the run identity. |
| `tags` | The labels, for every issue. A tag with the publication prefix (`publicatie:`) belongs to the publish flow and is kept. A tag changed on the case is written back as the issue's labels. |
| `startDate` | The day the issue was opened. OpenRegister cannot backdate an object's own creation time, so this is where it lives. |
| `endDate` | The day the issue was closed; cleared when it is reopened. |
| `plannedEndDate` | The milestone's due date, while the case has no planned end date of its own. The milestone title stays in the `mijlpaal` property. |
| `result` | For a closed issue, a result of the type `resultTypes` names for the case type and the state reason; cleared when the issue is reopened. |
| initiator role | The issue's author, when `userMap` maps it: a `role` of the case type's role type with `genericRole: initiator`. No role for an unmapped author. |
| notes | The comments: from the webhook as they come, and on the poll for every changed issue with comments. Each comment is filed once (by comment id), with its own time. |

The case is written as an import (`lifecycle: import`), so its state is taken as it comes. The case holds no GitHub ids: the issue's `github-issues` contract keeps the reference (`originId`), the readable key `owner/repo#n` (`originKey`) and the issue's address (`originUrl`). A published case is the origin of its publish contract, the issue its target. Inbound finds the case, and outbound the issue, through the contract in either direction (`contractObjectId`, `contractExternalId`); a case written before this keeps working from its old `externalReference` until `occ integriq:contracts:adopt-case-github-ids --apply` moves it.

### Values for dossiq's conduction-issues case types

The package holds no uuids. On an instance with dossiq's `conduction-issues` package (its ids are fixed), put these values in your overlay of `github-issues-settings`. The Issue case type defines every tracker property except `definitionOfDone`, `specificatie`, `branch` and `taken`. The package no longer writes `externeSleutel`, `repository`, `issueNummer` or `issueUrl`, so those definitions are unused.

```json
{
    "propertyDefinitions": {
        "0be24be1-2157-58fb-9e70-3757dbe32f61": {
            "trackerStatus": "7e6ae187-97c7-5866-bc6d-35a0d3a2fd44",
            "mijlpaal": "2e2ca972-e090-59a3-91b5-dc9ea9b0811a",
            "acceptatiecriteria": "95bf992e-89f7-55ce-9c06-484124f645b0",
            "publishTarget": "6882db50-06ed-59a3-822b-85995a2eb61c",
            "publicatieStatus": "a511570e-b3cd-50ee-8579-244601e4d860",
            "publicatieVoorstel": "b779ff2a-e33a-5813-bdc5-ab06e790bca8",
            "publicatieGoedgekeurd": "4e6a6e7a-2b93-5dc2-a449-c6073384b71d"
        },
        "703bd5fe-11be-5800-8bdd-ae1b72671b49": {},
        "a09be2c7-b170-52c7-8f59-596ae03daf9b": {},
        "176d44f4-b235-5397-bdd2-c01a19e12a7c": {},
        "0c56a54e-9bdf-55d2-b1fd-c9aa09ec4bb5": {}
    },
    "resultTypes": {
        "0be24be1-2157-58fb-9e70-3757dbe32f61": {
            "completed": "24e20c33-52fe-5ba4-84eb-bc4f03f8318e",
            "not_planned": "e4f1900d-9723-552e-a940-679285093d04"
        },
        "703bd5fe-11be-5800-8bdd-ae1b72671b49": {
            "completed": "d7d80b3a-d851-59e0-a899-ffec9af01171",
            "not_planned": "6ae1f731-d1d1-51ad-af27-ca4b5b5da7dd"
        },
        "a09be2c7-b170-52c7-8f59-596ae03daf9b": {
            "completed": "1d56e5a3-f080-5c1b-aa9e-6a0a346b9bc6",
            "not_planned": "5dc48830-0f64-5774-a965-75a652a24e56"
        }
    }
}
```

List the repositories in `repositories` of the `github-issues-settings` mapping. `github-issues-poll` reads the one `github-issues` synchronization once per repository, with the repository as a variable in the search query (`repo:{{ variables.repository }} is:issue`) and as the cursor key, so every repository keeps its own cursor. A new repository starts with a backfill of all its issues, open and closed. Run that backfill by hand and quietly, so the cases it writes notify nobody and are not published back to GitHub: start `github-issues-poll` once with `{"context": {"suppressEvents": true}}` (`POST /index.php/apps/openregister/api/flows/<flow uuid>/run`). The flag holds for that run and the `github-issue-inbound` runs it starts; the scheduled polls and the webhook keep notifying. Needs OpenRegister with `suppressEvents` (openregister#20690). Set `backfillClosed` to `false` to backfill only the open ones. GitHub's search answers at most 1,000 issues per query, so a large backfill takes more than one run: each run moves the cursor to the last issue it read. Within a run the poll reads one page at a time, one repository after the other, and hands each issue (with only its repository) to `github-issue-inbound`. After 5 pages (500 issues) or 600 seconds the run pauses and OpenRegister's flow worker goes on with it in a new process, from the repository and page it reached, so a run over many repositories fits in a 512 MB PHP process. The number of pages per slice is the `pollPagesPerSlice` setting of the `github-issues-settings` mapping, 5 by default (also when an organisation's overlay leaves it out); lower it when a slice runs short of memory. A repository whose read fails (GitHub answers 404, 409, 410 or 422 for a repository that is empty, has issues switched off or is out of the token's reach) is logged and skipped with its cursor held, and the other repositories still sync. Each repository's cursor moves only when the whole run completes.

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
7. Every trigger ships with an empty `runAs`. Set it to the account the sync writes as before you enable the flows. The sync account is `integriq-sync`: integriq creates it on install and upgrade, enabled, in the groups `integriq-sync` (the group dossiq, pipelinq and planninq grant the sync's rights to) and `service` (OpenRegister's service-account group), with a random password nobody knows. It is never changed when it exists. Naming it as `runAs` needs a grant: an administrator gives a standing grant over `integriq-sync` (OpenRegister's delegations, hydra#871), then sets `runAs` to `integriq-sync`. Integriq never writes `runAs` itself.

Without the Webhooks permission on a listed repository GitHub answers 403, and the registration says so. Comments and edits show as the token's owner.

#### An organisation hook instead

One hook for the whole organisation needs the token's Organization permission "Webhooks: Read and write" (a classic token: `admin:org_hook`) and an account that may manage the organisation's hooks (an owner). Configure it explicitly in your overlay: remove `perValue`, set the `create` path to `/orgs/{{ variables.organisation }}/hooks`, the `read` and `delete` paths to `/orgs/{{ variables.organisation }}/hooks/{{ id }}` and `fingerprint` to `["hookUrl", "variables.organisation"]`.

## Next step

Open `github-issues-poll`, run it as a dry run and check the counts against the issues you expect.

## Run-as user of the flows

The package ships its triggers with an empty `runAs`. Importing it sets each empty `runAs` to the administrator doing the import, so `github-webhook` and the other flows can be published; the runs then act with that user's rights. Set `runAs` on a draft by hand to use another user, or after a command line import, which has no signed-in user.
