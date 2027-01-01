# Jira and Tempo

Sync Jira issues to dossiq cases and Tempo worklogs to humaniq. Everything here is configuration: two sources, synchronizations, mappings and OpenRegister flows. Every sync is a flow run you can open, step by step.

## What the package writes

| From | To | Flow |
|---|---|---|
| A Jira issue | A dossiq case, and its result once the issue is done | `jira-issue-upsert` |
| A Jira comment | A synced note on the case, linked to the comment id; a long comment becomes labelled parts | `jira-issue-children` |
| A Jira watcher | A follower of the case, when the watcher resolves to an account (user map, e-mail address, display name) | `jira-issue-children` |
| A Jira attachment | A file of the case under its Jira file name, streamed through the `jira-cloud` source and fetched once; a `jira-attachments` contract keeps the attachment id, author and date, and files people added to the case stay | `jira-issue-attachments` |
| A parent or link | `parentCase`, `blockingCases`, `associatedCases` on the case; a Duplicate or Cloners link is a `relatedCases` entry with its nature (`linkRelations`) and the link's own words | `jira-issue-relations` |
| The reporter | `initiatorDisplayName` on the case, and an initiator role row when the reporter has an account and the case type names a reporter role type (`initiatorRoleTypes`) | `jira-issue-upsert` |
| A Tempo worklog | One or more humaniq time entries, as plain objects | `tempo-worklog-upsert` |
| Leave bookings | humaniq leave requests, merged across gaps of up to three days | `tempo-leave` |
| Lead and ticket issues | pipelinq leads and tickets, scrubbed of secrets and personal data, owned and assigned by the assignee, linked to the client their customer is | `crm-poll`, `crm-issue-upsert` |
| A comment on a lead or ticket issue | A synced note on the lead or ticket, from the scrubbed text | `crm-issue-notes` |
| An attachment of a lead or ticket issue | A file of the lead or ticket, fetched once; a `crm-attachments` contract keeps the attachment id, author and date | `crm-issue-attachments` |
| Prepaid hour cards | shillinq retainer pools and drawdowns | `strippenkaart-sync` |
| An issue Jira no longer lists | Tracker status `removed-in-jira` on its case | `jira-reconcile`, `jira-webhook` |
| A worklog Tempo no longer holds | `sourceStatus` `removed-in-tempo` on its time entries, found through the `tempo-worklogs` contracts (origin id the worklog, target the entry), a page of 100 contracts per Tempo lookup | `tempo-reconcile` |

The polls and the webhooks call the same sub-flows, so both write the same. Ids are deterministic: a case gets `uuidFor('jira:case:<issue id>', 'url')`, the uuid the Python importer gave it, so a case it loaded is updated rather than created twice. Its stored identifier is kept.

## Who handles and owns a case

The case's `assignee` is the account the Jira assignee resolves to through OpenRegister's `resolveUser`: the user map entry in `jira-tempo-settings`, then a unique e-mail address, then a unique display name. An unassigned issue, or an assignee without an account, gives a case without an assignee: no uid is invented and the reporter is never the assignee. A change of assignee in Jira, also its removal, is written on the next poll or webhook delivery, and a changed `assignee` in dossiq is written back to Jira by `jira-case-assignee` (an emptied one unassigns the issue).

The owner follows the same rule. The case write passes `["{{facts.behandelaar}}", "{{settings.unassignedOwner}}", "{{settings.caseOwner}}"]` to OpenRegister's `owner` option, which takes the first that names an existing account: the assignee's account, else `unassignedOwner`. `unassignedOwner` is the name `github-issues-settings` uses too; `caseOwner` is its former name and still works. Set `unassignedOwner` to the account the sync runs as, so an unassigned case is owned by that service account and not by a person; left empty, a new case is still owned by the run account and a stored case keeps its owner. OpenRegister always gives an object an owner, so "no personal owner" means the service account. The reporter reads the case through its initiator role, not through ownership.

A restricted Jira issue is imported too: its case is `confidentiality` `vertrouwelijk` (the level in `confidentiality.restricted`), and so is a case whose restricted fact could not be read. It gets no reporter role, because a role row grants its holder read on the case.

The flow's `runAs` account must be allowed to assign each case it moves: an administrator, or an account the case's authorization admits to `assign`. A case it may not hand over fails with the reason and is not written. Every owner change is an `ownership_handover` entry in the case's audit trail, written by that account. Needs OpenRegister with the `owner` option of the object-write step (openregister#17154); an older OpenRegister refuses the `jira-issue-upsert` flow on import.

## What a lead or ticket gets from Jira

| Jira | Lead | Ticket |
|---|---|---|
| The customer of the Tempo account | `submitterOrganisation`, and `client` when exactly one pipelinq client has that name | `reporterOrganisation`, and `client` likewise |
| Reporter | `submitterName`, `submitterEmail` | `reporterName`, `reporterEmail` |
| Assignee | `assignee` and the owner; nobody assigned stays unassigned | the same |
| Watchers | `collaborators` (accounts only, without the assignee) | `collaborators` |
| Comments | synced notes of the lead | synced notes of the ticket |
| Attachments | files of the lead | files of the ticket |
| Created | `submittedAt` | `occurredAt` |
| Status history (changelog) | `stageEnteredAt` | `statusChanges` |
| Due date | | `slaDeadline`, the end of that day in `timeZone` |
| Labels and the epic | `labels` | `channelMetadata.labels` |

The client match never creates a client: a customer no client has, or that two clients have, keeps only its name, and the `crmClient.match` of the item says which (`one`, `none`, `several`, `no-organisation`). `notes` holds no Jira key: on a lead it holds only a second end date when Jira holds two, on a ticket it stays empty. `channelMetadata` keeps what pipelinq has no field for: the Jira project, the WBSO value and the labels. Issue links and the parent other than an epic have no place on a lead or ticket and are not written. The Jira key stays in `externalKey` until the contracts hold it.

The owner change needs a `runAs` account that may assign leads and tickets: pipelinq's lead and ticket authorization declares no `assign`, so that is an administrator.

## What planninq gets from Jira

With `planning.enabled` in `jira-tempo-settings` (off in the package), `jira-issue-upsert` hands every unrestricted issue to `jira-issue-planning` after its case is written. Install planninq first.

| Jira | planninq |
|---|---|
| Project | A `project` with the Jira project key as `key`. A project with that key is used as it is; else one is created with the Jira project's name and `planning.projectStatus`. A key planninq does not accept (a capital letter and one to nine capitals or digits) is not planned. |
| Sprint (the `fields.sprint` field) | An `iteration` of that project: name, goal, start and end date, and state through `planning.sprintStatus` (`future` planned, `active` active, `closed` closed). The issue's active sprint counts, else its future one, else its last. |
| fixVersion | A `projectRelease`: name, description, start and release date, status archived, released or planned. The first version that is neither released nor archived counts, else the first. |
| Issue | A `task` with `zaakUuid` = its case, title, status (`planning.taskStatus`), priority, `issueType` (`epic` for an epic), `iteration`, `release`, `epic` (its parent epic's task, once that task exists), `storyPoints` from `fields.estimate` and `estimateSize` from `fields.tshirt`. |

The case then gets no `sprint`, `schatting` or `tshirt` property. A restricted issue is not planned, because a planninq task is read by every member of its project. No Jira id lands on a planninq object: the uuids are derived from the Jira ids, and the issue id and key live on the task's `jira-planning-tasks` contract. planninq numbers the task's own key.

planninq keeps an iteration's closed state, a release's released state and a new task's key to its own actions when a person writes them, and a flow writes as its run account. Until planninq accepts an import as such (ConductionNL/planninq#1910), a sprint closed in Jira stays open in planninq until it is closed there.

A Tempo worklog books to the same project: `tempo.projectMap` when it names the key, else the planninq project with that key, else the uuid `jira-issue-planning` creates that project with.

## Flows

| Flow | Runs |
|---|---|
| `jira-issues-poll`, `tempo-worklogs-poll`, `crm-poll` | Every 15 minutes. With `webhooksActive` set, a poll skips itself while the last one is less than a day old. |

`jira-issues-poll` reads the issues one page at a time and runs in slices, so a backfill of any size fits in a 512 MB PHP process and no request has to finish it. A repeat step reads a page and hands each of its issues to `jira-issue-upsert`; after 10 pages or 600 seconds the run pauses and OpenRegister's flow worker goes on with it in a new process, from the page it reached. When every case is written, a second pass reads the same issues again, with only their parent and links, and sets the relations, so a parent or a linked issue on a later page is found. The cursor moves only when the whole run completes: a run that fails or is cancelled reads the same issues again next time. While a run is paused its row in the run list shows its progress (pages done, the page cursor, slices used), and it can be cancelled (`POST /api/flow-runs/{uuid}/cancel`). The scheduled poll does not start while its previous run is paused; the webhooks and the reconciles run beside it and do not touch its cursor.

`tempo-worklogs-poll` runs the same way. A repeat step reads a page of worklogs, hands each worklog to `tempo-worklog-upsert` and the page's worklogs to `tempo-leave`, and pauses after 2 pages (100 worklogs) or 600 seconds. The slice is that small because 20 pages ran out of memory on a production instance at 512 MB (about 75 apps enabled, other cron jobs in the same process), and cloud.conduction.nl runs at 2. To change it, set `pollPagesPerSlice` in the `jira-tempo-settings` mapping (or the organisation's overlay of it) instead of editing the flow. A `slice` step before the repeat step reads that setting into the item, with 2 as the default when the mapping leaves it out, and the repeat step takes its `passesPerRun` from it. Lower it when a slice runs short of memory; a higher value only shortens a backfill where the instance has the memory to spare. The `pages` step also declares `replaySafe: true`, because its inner work only upserts: when a worker process dies in a slice, OpenRegister runs that slice again from the last finished one, up to three crashes, instead of starting the backfill over. `jira-issues-poll` declares it on its `pages` and `links` steps for the same reason. `github-issues-poll` does not, because it moves story statuses. A worklog carries only itself; the settings reach the sub-flows as a run constant. `tempo-leave` now runs once per page instead of once per run: a person whose leave appears on several pages has that year read back and written again for each of them, with the same result. The poll's own `polledAt` and the `tempo-worklogs` cursor move only when the last slice completes.

`tempo-leave` reads a person's whole year of worklogs, up to 5,000, in one call. It reads its settings before it splits that year into worklogs, and keeps them once per run (`runConstants`), so they are not copied onto every worklog. Each worklog then carries only the person's leave row (`keep: ["leaveRow"]`), not the whole year again. Before this change every worklog item held the full year response and the settings, so memory grew with the square of the year's size. On cloud.conduction.nl that ran a 512 MB worker out of memory at the same worklog three times.

In a dry run nothing is written, so a case the dry run would create does not exist for the relations pass. The run's summary says so under `counts`: `relationsOfUnstoredCases` (issues whose own case would only be created by the real run, so their relations are not set in the dry run) and `relationsUnresolved` (a parent or link whose case is not stored, in a real run an issue outside the synchronized projects).
| `jira-webhook`, `tempo-webhook` | On a signed delivery. A repeated delivery starts no second run. The delivery's JSON is the run's item (`issue`, `comment`, `webhookEvent`; `eventType`, `payload`); the request itself is at `context.request`. `jira-webhook` reads the issue back for `jira:issue_*` and `comment_*` events, so a Jira comment becomes exactly one synced note through `jira-issue-upsert`. Any other event ends the run without a step. The Jira webhook does not subscribe to worklogs: Tempo's own webhook carries them. |
| `jira-reconcile`, `tempo-reconcile`, `strippenkaart-sync` | Weekly. `jira-reconcile` and `tempo-reconcile` declare `suppressEvents`: they only correct what Jira and Tempo already hold, so they notify nobody (see [Run a resync quietly](#run-a-resync-quietly)). |
| `webhooks-ensure` | Daily, and from the source's Register webhook button. |
| `jira-attachments-backfill` | By hand, once, after the attachment flow is enabled. It declares `suppressEvents`, so it notifies nobody: gives cases written before it their files. Reads the issues that have attachments in the configured projects one page at a time, skips a restricted issue and one without a case, and hands the rest to `jira-issue-attachments`, in slices of at most 10 pages or 600 seconds. A second run fetches nothing. |
| `tempo-entry-created`, `tempo-entry-edited` | When a humaniq time entry is created or edited in cloud. They call `tempo-worklog-outbound`, which writes the entry to Tempo as a worklog when its case is a Jira issue and its employee has a Jira account in the user map, and stores a new worklog's id on the entry. Before it updates a worklog it reads it from Tempo and sends back every work attribute the worklog carries, because Tempo's update replaces the whole worklog. Only the WBSO attribute and the account attribute change, and only when the entry says otherwise. Writes by the inbound Tempo flows and by the write-back itself start nothing, and neither does a delete: deleting a worklog in Tempo stays manual. |
| `jira-issue-upsert`, `jira-issue-children`, `jira-issue-attachments`, `jira-issue-planning`, `jira-issue-relations`, `tempo-worklog-upsert`, `tempo-worklog-outbound`, `tempo-leave`, `crm-issue-upsert`, `crm-issue-notes`, `crm-issue-attachments` | Called by the flows above. |

Every flow arrives disabled.

## Run a resync quietly

A resync writes every case, lead, ticket and time entry again. The scheduled polls and the webhooks bring news, so they notify: a case assigned in Jira notifies its handler on cloud. A resync brings no news, so its run declares `suppressEvents`. Its writes, and the writes of the upsert flows it calls, then send no notification, put nothing on the activity stream, deliver no webhook and start no outbound flow, so nothing is sent back to Jira or Tempo. The audit trail still records every change.

- `jira-reconcile`, `tempo-reconcile` and `jira-attachments-backfill` declare it on their trigger. Nothing to switch.
- `jira-issues-poll`, `tempo-worklogs-poll` and `crm-poll` do not, because their scheduled runs must notify. For a resync, start one run by hand with the flag in its context:

  ```sh
  curl -u <admin> -X POST -H 'Content-Type: application/json' -H 'OCS-APIRequest: true' \
    https://<host>/index.php/apps/openregister/api/flows/<flow uuid>/run \
    -d '{"context": {"suppressEvents": true}}'
  ```

  The flag holds for that run only, through every slice and every sub-flow it starts. The next scheduled run notifies again. There is nothing to switch off afterwards.

Needs OpenRegister with `suppressEvents` (openregister#20690). An older OpenRegister ignores the key and the resync notifies as before.


1. Install dossiq's `conduction-issues` package first (`occ dossiq:package:install conduction-issues`). Its Issue case type has the fixed id `0be24be1-2157-58fb-9e70-3757dbe32f61`; every case write needs a case type, and refuses an empty one (`Property 'caseType' should match format 'uuid'`).
2. Import the package: Integriq, Configurations, Import, and choose this directory. Check the preview, then confirm.
3. Put your own values in the `jira-tempo-settings` mapping: site, projects, time zone, user map, case type (`caseType`: the id from step 1) and statuses, custom field ids, the Tempo account attribute and leave accounts. Keep the values out of this package. Either edit the mapping, or import an overlay that ships a mapping with the same slug, plus the `jira-issues`, `jira-issue-keys`, `jira-attachments` and CRM synchronizations with your project keys in their JQL. Set `comments.enabled` to `false` to sync the cases without their comments. The `jira-cloud` source registers its webhook for the same projects: `webhooks-ensure` hands the mapping's `projects` to it as `variables.projects`, each key quoted (`project in ("GO", "ABC")`), because an unquoted key that is a reserved JQL word makes Jira answer 400. While that list is empty the webhook is registered without a project filter, for every project, the same way the `jira-issues` synchronization reads every project. The source's own `configuration.webhook.variables.projects` is used only when the mapping has no `projects`.
4. Register the credentials in the credential broker: `jira-cloud-api-token` (generic-basic), `jira-cloud-webhook-secret` (generic-apikey), `tempo-cloud-api-token` (generic-bearer) and `tempo-cloud-webhook-secrets` (generic-apikey). Register them for the organisation, not as a personal credential: polls, webhooks and `occ` runs have no session, and a personal credential is refused there. Set the location and username of `jira-cloud` and enable both sources.
   Every trigger ships with an empty `runAs`. Set it, in your overlay or on the flow screen, to the account the sync writes as, before you enable the flow. The sync account is `integriq-sync`: integriq creates it on install and upgrade, enabled, in the groups `integriq-sync` (the group dossiq, pipelinq and planninq grant the sync's rights to) and `service` (OpenRegister's service-account group), with a random password nobody knows. It is never changed when it exists. Naming it as `runAs` needs a grant: an administrator gives a standing grant over `integriq-sync` (OpenRegister's delegations, hydra#871), then sets `runAs` to `integriq-sync`. Integriq never writes `runAs` itself. `unassignedOwner` ships as `integriq-sync`; an overlay that sets another account keeps it.
5. Upgrading from the hand-written sync? Run `occ maintenance:repair` after the import. Your `jira_tempo_sync` settings move into the package once; the old keys go after `jira-issues-poll` has run successfully. Secrets do not move: register them in step 4.
6. Publish the sub-flows the polls and webhooks call: `jira-issue-upsert`, `jira-issue-relations`, `jira-issue-children`, `jira-issue-planning`, `tempo-worklog-upsert`, `tempo-leave`, `crm-issue-upsert`, `crm-issue-notes` and `crm-issue-attachments`. Every imported flow arrives as a draft, and a dry run only goes into a sub-flow that is published: against a draft the sub-flow step reports `performed: false` and the run shows no outcomes. They have a manual trigger, so publishing them starts nothing; they run only when a flow calls them.
7. Run `jira-issues-poll` as a dry run from the flow screen. Open the run: every step shows what it would create, update or leave unchanged. Nothing is written.
8. Comments become synced notes (OpenRegister's [synced notes](https://github.com/ConductionNL/openregister/blob/main/docs/features/synced-notes.md)). Each note carries its Jira comment id (`<id>#<n>` for a part of a long comment), and a comment already copied is skipped on that id. A note an earlier load wrote without an id, with the same text, is adopted: it gets the id, and its text and author stay as they are. When the case holds two or more such notes the step leaves them alone and reports them as `ambiguous` in the run, so you can tidy them by hand. A Jira author without an account is written as an external author under their Jira name; no account is created. Needs OpenRegister with synced notes.
9. Enable the flows. Run `webhooks-ensure` once to register the Jira webhook and the Tempo subscriptions, then set `webhooksActive` to `true`.
10. Upgrading a package from before 27 Dec 2026? Time entries hold no Tempo reference any more (no `sourceRef`): the worklog id lives only on the `tempo-worklogs` contract, which every synced worklog already has, so `tempo-reconcile` and the write-back work on entries written earlier without a backfill. An entry created in cloud and written to Tempo before this change has no contract; its next edit creates a new worklog, so link it first by adding a contract (origin id the Tempo worklog id, target the entry uuid).

11. Upgrading from a package before 26 Dec 2026? Cases written earlier are owned by the sync account and may lack `originSystem`, the marker that keeps a Jira case off GitHub. One resync corrects assignee, owner, reporter, priority, confidentiality, case type and origin together (fill `unassignedOwner`, `propertyDefinitions`, `typeCaseTypes` and `initiatorRoleTypes` in `jira-tempo-settings` first): clear the stored cursor of the `jira-issues` synchronization and run `jira-issues-poll` quietly, with `{"context": {"suppressEvents": true}}` (see [Run a resync quietly](#run-a-resync-quietly)), so about 3,800 assigned cases do not each notify their handler (with `webhooksActive` set, the poll skips itself while the last poll is less than a day old, so clear `webhooksActive` for that run and set it again afterwards). Every issue goes through `jira-issue-upsert` again. Before you enable the GitHub flows, check that no case with a `jira-issues` contract is left without `originSystem`.

12. Upgrading from a package before 28 Dec 2026? Time entries and leave requests now name the real humaniq Employee, are owned by the employee's account, and carry `wbso`, `startedAt` and `endedAt`. A worklog or leave period of someone without an Employee for their account is no longer written. Set `tempo.wbsoAttribute` in the settings overlay to the key of the Tempo work attribute that marks WBSO hours (and `tempo.wbsoValues` when its yes values differ), and `tempo.projectMap` when Jira projects book to known projects. Then resync once: clear the stored cursor of the `tempo-worklogs` synchronization and run `tempo-worklogs-poll` quietly (`{"context": {"suppressEvents": true}}`), with `webhooksActive` cleared for that run and set again afterwards. Every worklog goes through `tempo-worklog-upsert` again, which also links entries to cases written after them, and every page runs `tempo-leave` for the people on it. Entries and leave requests written earlier for someone without an Employee are left as they are.

13. The write-back keeps a worklog's work attributes (since 28 Dec 2026). An edit on cloud reads the worklog from Tempo first, so it costs one more Tempo call. The WBSO attribute changes only when the entry's `wbso` differs, and is written as `tempo.wbsoWrite.yes` or `.no` (default `true` / `false`): set those in the overlay when your WBSO attribute is a list with other values. Run the resync of step 12 before you enable `tempo-entry-edited`, because entries imported earlier carry `wbso` false and an edit would write that to Tempo.

14. Upgrading a package from before 29 Dec 2026? Cases hold no Jira id any more: the issue key and browse address live on the issue's `jira-issues` contract (`originKey`, `originUrl`), and the write-back, Tempo, reconcile and the GitHub publish guard read them there. Cases written earlier still carry `originSystem`, `originIdentifier`, `externeSleutel` and `issueUrl`, and the mappings fall back to them until they are moved. Move them with `occ integriq:contracts:adopt-case-jira-ids` (a dry run that only counts), then the same command with `--apply`, then the dry run once more: `casesCleared` reads 0. A Jira case without a `jira-issues` contract is left as it is and counted in `noContract`. The case's `identifier` stays the issue key.

15. Cleaning an instance in one go (since 29 Dec 2026): `occ integriq:contracts:adopt-external-refs --dry-run` counts, per schema, the cases (Jira, GitHub) and time entries (Tempo `sourceRef`) that still carry an external reference and how many have no contract; the same command without `--dry-run` moves them onto their contracts and empties the fields. A time entry without a `tempo-worklogs` contract gets one (origin the worklog id, target the entry), which also does the linking step 10 asks for. Run the dry run again afterwards: every line reads 0 to change.

### Values for dossiq's conduction-issues case types

Conduction's own values are in `examples/conduction-issues/jira-tempo-settings.json` (apply them as the overlay; `IssueKindsAsCaseTypesTest` runs them through the mappings). An issue type that `types` does not name is not routed: it keeps `caseType` (Issue) and its `type` property. `types` names Bug, Epic, Story, Improvement, New Feature, Task, Sub-task and Question out of the box.

The package holds no uuids. On an instance with dossiq's `conduction-issues` package 1.3.0 or later (its ids are fixed), put these values in your overlay of `jira-tempo-settings`, next to `caseType` (`0be24be1-2157-58fb-9e70-3757dbe32f61`, Issue, for an issue type `typeCaseTypes` does not name). Taak, Bug, Wens and Vraag each have their own property definitions, so `propertyDefinitions` is keyed by case type uuid; Issue alone defines `type`, which a routed case does not get. `eersteReactie` and `vergaderdatum` have no definition on these types and stay name-only. `components.values` maps Jira component names, in lower case, to the app ids of the component choice list, the former app names included; extend it with your own Jira component names, and any other name lands as `overig`.

```json
{
    "typeCaseTypes": {
        "taak": "d38663fc-6869-5748-95ed-b0ba11d79186",
        "bug": "8e7b10a0-a178-599c-a996-dc27f51958d3",
        "wens": "4e67e4da-2c88-5260-8211-4cb03f438648",
        "vraag": "3ded704c-3a9b-5a22-b963-0934cf4c404e",
        "epic": "703bd5fe-11be-5800-8bdd-ae1b72671b49"
    },
    "propertyDefinitions": {
        "0be24be1-2157-58fb-9e70-3757dbe32f61": {
            "externeSleutel": "f18d026b-191f-5475-9ee3-125ed58c8be1",
            "type": "160367e8-8a4d-5c19-ae08-9053aba079d3",
            "component": "35be5195-3b52-54a0-a055-63858aedaa56",
            "issueUrl": "883c7e24-48e2-539d-9152-27d54e15d567",
            "trackerStatus": "7e6ae187-97c7-5866-bc6d-35a0d3a2fd44",
            "sprint": "63c5192a-e480-529c-bb8f-ef76d1d33fb2",
            "publicatieStatus": "a511570e-b3cd-50ee-8579-244601e4d860",
            "acceptatiecriteria": "95bf992e-89f7-55ce-9c06-484124f645b0",
            "schatting": "54bf9dcc-794e-50ce-8271-1a17ddc4f11a",
            "tshirt": "91bc9d35-6e52-577e-a618-6c4fdbf31e08"
        },
        "d38663fc-6869-5748-95ed-b0ba11d79186": {
            "externeSleutel": "74a00537-c207-5fec-8298-ff5a47a558d8",
            "component": "0fab4fb5-4f97-58d5-8f5b-c0f43b9e65f5",
            "issueUrl": "b7aff080-5b35-58fe-b68e-d01a2c74b7a2",
            "trackerStatus": "12d67428-aaac-5725-b534-dbf2267a4dd5",
            "sprint": "90c8e93f-5ab1-5904-8c81-ff370836e18c",
            "publicatieStatus": "cd769683-9042-5b27-b024-00fc4aefd6d4",
            "acceptatiecriteria": "b35a5c69-3d4f-51c0-a459-bf311a7eebf9",
            "schatting": "8e70d819-c3b5-518f-b88b-804b98fa53d1",
            "tshirt": "91d4844b-5426-530d-a791-dd66ba1ba7eb"
        },
        "8e7b10a0-a178-599c-a996-dc27f51958d3": {
            "externeSleutel": "2bcdec9a-a2d6-5867-9978-fc8954e39a70",
            "component": "deb44f49-e22c-5005-aca3-8662069d2255",
            "issueUrl": "87e0d00e-2fae-5e08-8cd3-ebffb7eeed76",
            "trackerStatus": "9cd3dbd2-5ae1-5782-974a-e7df628b0a4d",
            "sprint": "606716c5-4128-5822-a0db-2dab0817b877",
            "publicatieStatus": "a2f76417-9b2b-5247-8f44-ed7b1659f6b8",
            "acceptatiecriteria": "69b83c59-cb19-5019-9255-7a27a83acd3e",
            "schatting": "7cc7850f-7d19-5808-b1fb-dc51a15a17b7",
            "tshirt": "cce61397-a4c1-5c1a-b27e-631f41eaa4ff"
        },
        "4e67e4da-2c88-5260-8211-4cb03f438648": {
            "externeSleutel": "a3cbbb75-9dec-55ba-b300-72225837a4c7",
            "component": "71d5b356-e747-57a8-8e34-db228c41e73f",
            "issueUrl": "672d326e-045b-5887-98e7-61ace5b7a5f8",
            "trackerStatus": "03876c6b-f9cf-5e64-b53d-348953eecdf2",
            "sprint": "56cc4882-3c18-5f19-9e5a-bd32e7e46b11",
            "publicatieStatus": "ca8eb76f-18cf-5c6f-be34-93eacd46a4ec",
            "acceptatiecriteria": "4eec3c34-0226-5cee-91c2-092a4b0d7280",
            "schatting": "6cde4706-a9c0-5ec0-bb98-cb47f4e6d563",
            "tshirt": "1ef3a4c7-9901-5e18-9a8d-fc33cd1e1c6e"
        },
        "3ded704c-3a9b-5a22-b963-0934cf4c404e": {
            "externeSleutel": "66430257-bbaf-5fbf-bd3d-f209ed7b8ee6",
            "component": "87658dc3-c8cc-5f5d-982c-80ac7865a6d7",
            "issueUrl": "dfd16ffb-afb8-5152-84e6-52931e49933d",
            "trackerStatus": "3aec8156-c10b-5189-9d7d-cda85492ef82",
            "sprint": "72dc7740-aa96-542d-ac3e-0a428b13a348",
            "publicatieStatus": "eeaa2075-e957-51d1-8fd2-d697770ea369",
            "acceptatiecriteria": "afeb95dc-10ca-59ef-b78f-677ecc424298",
            "schatting": "9a73235d-f40f-58ef-9783-d970f2f8a56b",
            "tshirt": "7be363ac-eb50-5078-a004-6b07a7b981e2"
        },
        "703bd5fe-11be-5800-8bdd-ae1b72671b49": {
            "externeSleutel": "8a738287-3bc7-588a-9588-0df027a75550",
            "component": "f544e171-a157-5559-978c-09b2d6d7ecc5"
        }
    },
    "components": {
        "unknown": "overig",
        "values": {
            "app-versions": "versioniq",
            "buildiq": "buildiq",
            "decidesk": "decidiq",
            "decidiq": "decidiq",
            "docudesk": "filinq",
            "doriath": "keepiq",
            "dossiq": "dossiq",
            "filinq": "filinq",
            "hermiq": "hermiq",
            "hrmq": "humaniq",
            "humaniq": "humaniq",
            "integriq": "integriq",
            "keepiq": "keepiq",
            "larpingapp": "larpinq",
            "larpinq": "larpinq",
            "launchpad": "launchpad",
            "learniq": "learniq",
            "mydash": "launchpad",
            "nextcloud-vue": "nextcloud-vue",
            "nldesign": "thematiq",
            "openbuild": "buildiq",
            "opencatalogi": "opencatalogi",
            "openconnector": "integriq",
            "openregister": "openregister",
            "pipelinq": "pipelinq",
            "planix": "planninq",
            "planninq": "planninq",
            "portaliq": "portaliq",
            "procest": "dossiq",
            "scholiq": "learniq",
            "shillinq": "shillinq",
            "softwarecatalog": "stackiq",
            "stackiq": "stackiq",
            "thematiq": "thematiq",
            "versioniq": "versioniq"
        }
    }
}
```

## Test it

`tests/postman/integriq-jira-tempo-flows.postman_collection.json` runs the dry run, a real run and a second run that changes nothing, against `tests/mocks/atlassian/server.py`.
