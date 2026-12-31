# Keep Nextcloud in sync with Jira and Tempo

Read your Jira issues and Tempo worklogs into Nextcloud while you move off Jira. Issues and their comments become Issue cases in dossiq, worklogs and leave become hours in humaniq, and the CRM, BEHEER and ISO projects become pipelinq records. The sync only reads: it never writes to Jira or Tempo.

The historical load is done once, from a dump, by the jira-migration importer. This sync keeps the instance current from then on and fills the gap since the dump. Both give every object the same id, so a rerun of the importer and a sync run update the same cases and hours instead of adding copies.

## What ships

- A **source** `jira-cloud` for the Jira Cloud REST API v3, with HTTP Basic login. It ships **disabled**, with no site URL and no e-mail address.
- A **source** `tempo-cloud` for the Tempo REST API v4, with a bearer token. It ships **disabled**.

Neither source holds a token. Both name a credential in the OpenRegister credential broker, which keeps the token inject-only: integriq reads it at call time and it never shows up in a source, a call log or a log line.

## 1. Create the tokens

- **Jira**: sign in as the account the sync reads as, open *Atlassian account settings → Security → API tokens* and create a token. That account needs browse access to every project you sync.
- **Tempo**: in Jira, open *Tempo → Settings → API integration* and create a token with read access to worklogs and work attributes.

## 2. Register them with the credential broker

In Nextcloud, open *OpenRegister → Credentials → Add credential*, and add two credentials:

| Name | Provider | Secret | Allowed apps |
|---|---|---|---|
| `jira-cloud-api-token` | Generic HTTP Basic password | the Jira API token only, not the e-mail address | integriq |
| `tempo-cloud-api-token` | Generic bearer token | the Tempo token | integriq |

Use an organisation credential, so the background job can use it when nobody is signed in.

Or through the API, as an administrator:

```bash
curl -u admin -X POST https://<your-nextcloud>/apps/openregister/api/credentials \
  -H 'Content-Type: application/json' \
  -d '{"name": "jira-cloud-api-token", "provider": "generic-basic", "scope": "organisation", "allowedApps": ["integriq"], "secret": "<token>"}'
```

Repeat with `tempo-cloud-api-token` and `generic-bearer`. Type the token at the prompt or read it from a file; do not leave it in your shell history.

## 3. Fill in and enable the sources

1. Open *Integriq → Sources → Jira Cloud*. Set the location to `https://<site>.atlassian.net` and the username to the e-mail address of the Jira account. Enable the source.
2. Open *Tempo Cloud* and enable it. Its location is already `https://api.tempo.io/4`.
3. Test both. The Jira test reads `/rest/api/3/myself` and passes only when Jira answers with an account. An expired Jira token does not answer 401: it answers that call with 404 and every search with an empty result, so a "credential not accepted" here means: make a new token.

## 4. Dry run, then the real run

The sync runs as one background job, every 15 minutes. It is off until you switch it on, and it starts as a dry run: it reads and maps everything and compares it with what is stored, but writes nothing and does not move on.

Its settings are one JSON value in integriq's app config. As an administrator:

```bash
occ config:app:set integriq jira_tempo_sync --value '{
  "enabled": true,
  "dryRun": true,
  "site": "https://<site>.atlassian.net",
  "projects": ["ABC", "DEF"],
  "timeZone": "Europe/Amsterdam",
  "caseType": "<uuid of the Issue case type>",
  "userMap": {"<Atlassian account id>": "<Nextcloud user id>"}
}'
```

| Setting | Default | What it does |
|---|---|---|
| `enabled` | `false` | The job does nothing until this is `true`. |
| `dryRun` | `true` | Read, map and compare only. Set to `false` for the real run. |
| `site` | empty | Your Jira site, used for the link from a case back to its issue. |
| `projects` | all | The Jira project keys to read. Empty reads every project the account can see. |
| `timeZone` | `Europe/Amsterdam` | The time zone of the Jira account, which Jira uses to compare `updated`. |
| `caseType` | empty | The Issue case type of the conduction-issues package in dossiq. |
| `caseTypes` | empty | `split` puts each issue on the case type of its Jira issue type: Epic, Beheermelding (Verstoring, Klantvraag and the other service desk types), Partnerbesluit (Besluit) and ISO-registratie (the ISO types); the rest stay Issues. Needs conduction-issues 1.2.0 in dossiq. Leave it empty on an older package. |
| `userMap` | empty | Atlassian account id to Nextcloud user id, for reporter and assignee. |
| `watchers` | `true` | Jira watchers who are in `userMap` follow their case, so they get its notifications. |
| `tempoWebhookSecret` | empty | The credential id of the Tempo webhook subscriptions' shared secret in the credential broker. Empty refuses every Tempo delivery. |
| `webhookSecret` | empty | The credential id of the Jira webhook secret in the credential broker. Empty refuses every webhook delivery. |
| `cases`, `timeEntries`, `leaveRequests` | `dossiq`/`case`, `humaniq`/`timeEntry`, `humaniq`/`leaveRequest` | Where cases, hours and leave are written. |

No token goes in here: the tokens stay in the credential broker.

Hours are booked through humaniq itself: the sync asks humaniq to store each worklog as a time entry (humaniq's time-entry booking command), under the same id the historical load used, so humaniq's own rules (closed periods, locked timesheets) apply. This needs a humaniq that keeps synced entries in step by their id; with an older humaniq, and in a dry run, the sync writes the hours into humaniq's register as before. Marking hours *removed in Tempo* goes through the same command.

Each run first checks the Jira credential, then reads the issues changed since the last complete run (`updated`) with their new comments, then the Tempo worklogs (`updatedFrom`). For each person with a changed booking on VERLOF or CONDUCTION, it reads that person's whole year again and merges the leave into ranges, as the importer does. The first run starts from the end of the dump, 24 August 2026. Each read starts one minute before where the last one ended, and an object whose fields did not change is skipped, so a run over unchanged data writes nothing. A read that stops early (an error, or Jira or Tempo asking to wait) leaves its starting point where it was, and the next run reads the same window again.

The watchers of a changed issue who are in `userMap` follow its case, the same follow as the case's Follow button, so they get its notifications. A watcher without a Nextcloud account follows nothing. Adding a watcher does not change an issue in Jira and sends no event, so a new watcher is picked up the next time the issue itself changes. The sync only adds follows: someone who stops watching the issue in Jira keeps following the case until they unfollow it in Nextcloud, and a follow someone switched to quiet stays quiet.

A restricted Jira issue (one whose issue restriction names groups or project roles) is held back: it gets no case, its comments are not posted and its watchers follow nothing, so it never becomes a case everyone with access to cases can open. The run counts these issues as `restricted`, in the issue read and in the CRM read, and a webhook delivery for one answers `restricted`. Jira returns an empty restriction on every other issue; that is not a restriction. A case that already exists for an issue that is restricted later stays as it is: check it by hand. Restricted issues will be synced once they can map to a confidential case that only the restriction's groups can open.

A comment longer than a Nextcloud note can hold (1,000 characters) arrives whole as numbered notes, `(1/3) ...`, `(2/3) ...`, exactly as the historical load wrote it.

Check the counts in the Nextcloud log (`jira-tempo-sync.run`: created, updated, unchanged and failed per read, plus followed, present, refused and failed for the watchers; never values). When they look right, set `dryRun` to `false`.

The sync never deletes anything in Nextcloud. Once a week a second job lists every issue of the configured `projects` and gives the case of an issue that is gone from Jira the tracker status *removed in Jira*; the case keeps everything else. It only runs with `projects` set, and it marks nothing when the Jira credential is refused or Jira lists no issue at all.

### Jira webhook deliveries

Between runs, Jira can tell integriq about a change as it happens. The `jira-webhook` flow of the configuration package answers Jira's webhook deliveries at an address of OpenRegister's flow webhooks:

```
POST https://<your-nextcloud>/index.php/apps/openregister/api/flows/hooks/<token>
```

The `<token>` is random and is made when the flow is saved, so there is no fixed address to type in. You do not register the webhook by hand: run `webhooks-ensure` (the package README, step 9) and it registers the address with Jira. Do not register the old `/apps/integriq/api/jira-tempo-sync/webhook` address: it belongs to the hand-written sync, which the package replaces, and it answers 404 once that sync is removed.

1. Make a webhook secret (a long random string) and store it in the credential broker as an inject-only credential with `allowedApps` integriq, the same way as the tokens. Put its credential id in the settings as `"webhookSecret": "<credential id>"`. The secret itself never goes into the settings.
2. That is all. When the sync is enabled with `dryRun` set to `false` and `projects` filled in, the background job registers the webhook in Jira itself, with the Jira token: for the issue, comment, worklog, issue-link and project events, filtered on your `projects`, signed with that secret. It keeps only the webhook's id. Change the projects or the secret and it replaces the webhook; switch the sync off or back to a dry run and it removes it. The log line is `jira-tempo-sync.webhook.registration`. The Jira account behind the token must be a Jira administrator, because admin webhooks need that right.

Every delivery must carry a valid `X-Hub-Signature` over its body under that secret, or integriq refuses it (401) without reading anything. A delivery has no user session, so integriq never reads the secret: OpenRegister checks the signature itself and only answers yes or no. That needs an OpenRegister that can do this check without a session; an older one refuses every delivery (401, with the log line `integriq.webhook: delivery refused`), and the background job then keeps the sync going on its own. A delivery is handled once per `X-Atlassian-Webhook-Identifier`; a retry is acknowledged and skipped. Integriq takes only the event and the issue id from the body. It then reads the issue again through the Jira API and maps it exactly as the background job does, so a forged or stale body never becomes data. A deleted issue gives its case the tracker status *removed in Jira*; nothing is deleted. Comments still arrive with the background job, not with the delivery, so they are never posted twice.

Once the webhook is registered, the background job reads Jira only once a day, as a safety net for anything a delivery missed; Tempo follows its own subscriptions (below). Until then (and in every dry run) it reads Jira every 15 minutes. A comment delivery posts the issue's comments that are not yet a note on the case, so a comment shows up within moments. A comment already on the case is never posted twice: the sync compares the comment text with the notes already there, counted, so two equal comments still give two notes.

The answer says what happened, never what was in it: `refused`, `repeat`, `ignored` (an event the sync does not read), `out-of-scope` (a project not in `projects`), `restricted` (a restricted issue, held back), `created`, `updated`, `unchanged`, `removed-in-jira`, `jira-unreadable` (503, Jira retries) or `failed`. The log line is `jira-tempo-sync.webhook`.

### Tempo webhook deliveries

Tempo Cloud can also push worklog changes. The `tempo-webhook` flow answers at its own address, `/index.php/apps/openregister/api/flows/hooks/<token>` with a random token that `webhooks-ensure` hands to Tempo, so you do not type it anywhere (do not register the old `/apps/integriq/api/jira-tempo-sync/tempo-webhook` address either: it answers 404 once the hand-written sync is removed). It answers the GET Tempo sends once to check a new subscription gets its `randomString` back as plain text (only while the sync is enabled), and each POST must carry a `Tempo-Signature` that is the HMAC-SHA256 of the body followed by `Tempo-Timestamp`, under the subscription's shared secret. Integriq registers the subscriptions itself (one per worklog event) once the sync is enabled and out of dry run. Before that, create a plain inject-only credential in the credential broker that integriq may use, with any placeholder value, and put its id in the setting `tempoWebhookSecret`: integriq writes the subscriptions' shared secrets into it, so they never appear in a setting or a log. Without it no subscription is made and every delivery is refused (401) unread. A subscription Tempo switched off after failed deliveries is switched back on by the next run; switching the sync off removes the subscriptions. Each `eventId` is handled once. Integriq takes only the worklog id from the body, reads the worklog again through the Tempo API and writes it exactly as the background job does, including the leave of that person's year. A deleted worklog is left to the weekly check, which marks its hours *removed in Tempo*. Once the subscriptions are registered, the background job reads Tempo only once a day, as a safety net for anything a delivery missed; until then it reads Tempo every 15 minutes.

### CRM projects into pipelinq

The same job can also keep the CRM projects in step: AQ leads become pipelinq leads on the Sales pipeline, and BEHEER and BKISS issues become tickets on the Service pipeline. Every BKISS ticket points at one SLA policy, *SLA BKISS (uit Jira)*. The mapping and the ids are the jira-migration importer's, so the historical load and the sync update the same objects.

Before you switch it on:

1. Install pipelinq's crm-sales-and-service example set (`occ openregister:example-set:install`). The sync looks up its Sales and Service pipelines by title and by their stage names, and refuses to run without them rather than create a second copy.
2. Make sure the people who work on leads and tickets have a Nextcloud account with the same e-mail address or display name as in Jira. An assignee without a matching account is left empty and counted in the log.

Then add `crm` to the settings:

```json
"crm": {"enabled": true}
```

| Setting | Default | What it does |
|---|---|---|
| `crm.enabled` | `false` | The CRM read does nothing until this is `true` (and `enabled` above). |
| `crm.pipelines`, `crm.slaPolicies`, `crm.leads`, `crm.tickets` | `pipelinq`/`pipeline`, `sla`/`slaPolicy` (pipelinq keeps SLA policies in its own `sla` register), `pipelinq`/`lead`, `pipelinq`/`ticket` | Where the pipelines are found and the objects written. |

It follows `dryRun` like the rest of the sync and keeps its own starting point. Titles, descriptions and comments go through the private-mode scrub before anything is written: secrets, key material, BSN, IBAN and birthdates are replaced with `[REDACTED:<type>]`; client names stay. A read that is incomplete writes nothing. The SLA policy is written once as an inactive draft with a placeholder term; fill in the agreed terms and activate it, and later runs leave it alone. The log line is `jira-tempo-sync.crm` (counts only).

### Strippenkaarten into shillinq

A strippenkaart is a prepaid hour card: a Tempo account in the category *Strippenkaart*. The hours bought are the Jira issues of type *Budget* in the BUDGET project whose *Account* is that card, and every worklog booked on the card draws it down. The sync turns each card into a shillinq prepaid pool with its bundles and its remaining hours, and each worklog on it into a drawdown linked to the same humaniq time entry the worklog sync writes. The ids are the ones the historical import uses, so the two land on the same objects.

A worklog draws on the card its own *Account* attribute names. A worklog without that attribute draws on the card of its issue. A worklog on a card's issue that is booked to another account does not draw on the card.

1. Install shillinq with prepaid pools (the `prepaid-hour-bundles` change). The sync writes to shillinq's `retainerPool` and `retainerDrawdown` schemas.
2. Add `strippenkaart` to the settings:

```json
"strippenkaart": {"enabled": true}
```

| Setting | Default | What it does |
|---|---|---|
| `strippenkaart.enabled` | `false` | The strippenkaart pass does nothing until this is `true` (and `enabled` above). |
| `strippenkaart.pools`, `strippenkaart.drawdowns` | `shillinq`/`retainerPool`, `shillinq`/`retainerDrawdown` | Where the pools and drawdowns are written. |

A card's balance depends on every worklog ever booked on it, so this is a full pass, not an incremental one. It runs once a week with the reconcile job. It reads all Tempo accounts, the Budget issues, the issues on a card and all worklogs, and writes nothing when one of those reads is incomplete. It follows `dryRun`, and a pass over unchanged data changes nothing. Jira holds no price for a bundle, so a pool counts in hours: fill in prices in shillinq. The log line is `jira-tempo-sync.strippenkaart` (counts only).

## 5. Switch off once Jira is dropped

When the hub has proven itself and Jira is cancelled:

1. Set `enabled` to `false` in `jira_tempo_sync`, then disable the `jira-cloud` and `tempo-cloud` sources.
2. Delete the two credentials from the credential broker, and revoke the tokens in Atlassian and Tempo.

The cases and hours stay; only the sync stops.
