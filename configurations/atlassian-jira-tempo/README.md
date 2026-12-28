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

The owner follows the same rule. The case write passes `["{{facts.behandelaar}}", "{{settings.caseOwner}}"]` to OpenRegister's `owner` option, which takes the first that names an existing account: the assignee's account, else `caseOwner`. Set `caseOwner` to the account the sync runs as, so an unassigned case is owned by that service account and not by a person; left empty, a new case is still owned by the run account and a stored case keeps its owner. OpenRegister always gives an object an owner, so "no personal owner" means the service account. The reporter reads the case through its initiator role, not through ownership.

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
| `jira-issue-upsert`, `jira-issue-children`, `jira-issue-attachments`, `jira-issue-relations`, `tempo-worklog-upsert`, `tempo-worklog-outbound`, `tempo-leave`, `crm-issue-upsert`, `crm-issue-notes`, `crm-issue-attachments` | Called by the flows above. |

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
   Every trigger ships with an empty `runAs`. Set it, in your overlay or on the flow screen, to the account the sync writes as, before you enable the flow.
5. Upgrading from the hand-written sync? Run `occ maintenance:repair` after the import. Your `jira_tempo_sync` settings move into the package once; the old keys go after `jira-issues-poll` has run successfully. Secrets do not move: register them in step 4.
6. Publish the sub-flows the polls and webhooks call: `jira-issue-upsert`, `jira-issue-relations`, `jira-issue-children`, `tempo-worklog-upsert`, `tempo-leave`, `crm-issue-upsert`, `crm-issue-notes` and `crm-issue-attachments`. Every imported flow arrives as a draft, and a dry run only goes into a sub-flow that is published: against a draft the sub-flow step reports `performed: false` and the run shows no outcomes. They have a manual trigger, so publishing them starts nothing; they run only when a flow calls them.
7. Run `jira-issues-poll` as a dry run from the flow screen. Open the run: every step shows what it would create, update or leave unchanged. Nothing is written.
8. Comments become synced notes (OpenRegister's [synced notes](https://github.com/ConductionNL/openregister/blob/main/docs/features/synced-notes.md)). Each note carries its Jira comment id (`<id>#<n>` for a part of a long comment), and a comment already copied is skipped on that id. A note an earlier load wrote without an id, with the same text, is adopted: it gets the id, and its text and author stay as they are. When the case holds two or more such notes the step leaves them alone and reports them as `ambiguous` in the run, so you can tidy them by hand. A Jira author without an account is written as an external author under their Jira name; no account is created. Needs OpenRegister with synced notes.
9. Enable the flows. Run `webhooks-ensure` once to register the Jira webhook and the Tempo subscriptions, then set `webhooksActive` to `true`.
10. Upgrading a package from before 27 Dec 2026? Time entries hold no Tempo reference any more (no `sourceRef`): the worklog id lives only on the `tempo-worklogs` contract, which every synced worklog already has, so `tempo-reconcile` and the write-back work on entries written earlier without a backfill. An entry created in cloud and written to Tempo before this change has no contract; its next edit creates a new worklog, so link it first by adding a contract (origin id the Tempo worklog id, target the entry uuid).

11. Upgrading from a package before 26 Dec 2026? Cases written earlier are owned by the sync account and may lack `originSystem`, the marker that keeps a Jira case off GitHub. One resync corrects assignee, owner, reporter, priority, confidentiality, case type and origin together (fill `caseOwner`, `propertyDefinitions`, `typeCaseTypes` and `initiatorRoleTypes` in `jira-tempo-settings` first): clear the stored cursor of the `jira-issues` synchronization and run `jira-issues-poll` quietly, with `{"context": {"suppressEvents": true}}` (see [Run a resync quietly](#run-a-resync-quietly)), so about 3,800 assigned cases do not each notify their handler (with `webhooksActive` set, the poll skips itself while the last poll is less than a day old, so clear `webhooksActive` for that run and set it again afterwards). Every issue goes through `jira-issue-upsert` again. Before you enable the GitHub flows, check that no case with a `jira-issues` contract is left without `originSystem`.

12. Upgrading from a package before 28 Dec 2026? Time entries and leave requests now name the real humaniq Employee, are owned by the employee's account, and carry `wbso`, `startedAt` and `endedAt`. A worklog or leave period of someone without an Employee for their account is no longer written. Set `tempo.wbsoAttribute` in the settings overlay to the key of the Tempo work attribute that marks WBSO hours (and `tempo.wbsoValues` when its yes values differ), and `tempo.projectMap` when Jira projects book to known projects. Then resync once: clear the stored cursor of the `tempo-worklogs` synchronization and run `tempo-worklogs-poll` quietly (`{"context": {"suppressEvents": true}}`), with `webhooksActive` cleared for that run and set again afterwards. Every worklog goes through `tempo-worklog-upsert` again, which also links entries to cases written after them, and every page runs `tempo-leave` for the people on it. Entries and leave requests written earlier for someone without an Employee are left as they are.

13. The write-back keeps a worklog's work attributes (since 28 Dec 2026). An edit on cloud reads the worklog from Tempo first, so it costs one more Tempo call. The WBSO attribute changes only when the entry's `wbso` differs, and is written as `tempo.wbsoWrite.yes` or `.no` (default `true` / `false`): set those in the overlay when your WBSO attribute is a list with other values. Run the resync of step 12 before you enable `tempo-entry-edited`, because entries imported earlier carry `wbso` false and an edit would write that to Tempo.

## Test it

`tests/postman/integriq-jira-tempo-flows.postman_collection.json` runs the dry run, a real run and a second run that changes nothing, against `tests/mocks/atlassian/server.py`.
