# Design: jira-tempo-sync

## Context

- jira-migration `importer/transform.py` is the mapping truth. Ids: `deterministic_uuid(kind, ident) = uuid5(NAMESPACE_URL, "jira:<kind>:<ident>")`. Kinds in use: `project` (project key), `issue` (Jira's numeric issue id, not the key), `link`, `worklog` (Tempo worklog id), `worklog-part` (`<worklog uuid>#<n>` for a worklog split over humaniq's cap per booking), `employee` (Atlassian account id), `leave` (`<account>:<type>:<start date>`). CRM objects use `pipelinq-<kind>` (`pipelines/crm.py`).
- jira-migration `importer/incremental.py` already reads the gap since the dump: `/rest/api/3/myself` as the token probe, `/rest/api/3/search/jql` with `nextPageToken`, Tempo `/4/worklogs?updatedFrom=`, 0.25 s between calls per host.
- OpenRegister `lib/Settings/credential-providers.json`: `generic-basic` (the secret is the password or token only, the username stays readable in the app's config) and `generic-bearer` (the bare token). Both are inject-only.
- integriq resolves a `{credentialRef: {...}}` placeholder anywhere under `configuration.authentication` at call time (`BrokeredCallService::hydrateInjectableCredentials`). The Udemy Business and AFAS templates are worked examples of Basic and of a token header.

## Decisions

### D1: Two source templates, disabled, holding no organisation's values

`jira-cloud` has `location` empty (the administrator sets `https://<site>.atlassian.net`), `auth: basic`, `configuration.authentication.username` empty and `configuration.authentication.password` a placeholder naming the credential `jira-cloud-api-token` (provider `generic-basic`). `tempo-cloud` has `location: https://api.tempo.io/4`, a `Bearer` header rendered from `configuration.authentication.token`, a placeholder naming `tempo-cloud-api-token` (provider `generic-bearer`). Both ship `isEnabled: false`.

Alternative considered: a top-level `credentialRef`, which the broker proxies host-locked. Rejected: that needs a provider with a fixed base URL, and every Jira site has its own host.

### D2: The Jira probe checks the body

`probeEndpoint: /rest/api/3/myself` and `probeExpect: {"bodyHas": "accountId"}`. A 200 without `accountId`, or a 404, reads as "credential not accepted". Tempo's probe is `/work-attributes`, which answers 401 on a bad token, so a status check is enough.

### D3: Ids are the importer's

`JiraIds::uuid(kind, ident)` is a PHP port of `deterministic_uuid`, tested against values computed by the Python function. Every mapping writes `@self.id` from it. A historical load and a live run therefore converge on the same objects.

The importer gives `jira:issue:<id>` to the planniq task of an issue and `jira:case:<id>` to the dossiq case (its cases pipeline, `importer/pipelines/cases.py`); the sync uses the same `jira:case:<id>`, so the local historical load and the live sync converge and no uuid is on two objects. (Until 20 Dec 2026 the sync used `jira:dossiq-case:<id>`, from before the importer had a cases pipeline; nothing was written with it.) The Jira key goes in as the case's `identifier` in the create call: dossiq freezes a case number once issued and cases cannot be deleted, which left about 60 duplicates on a local load that set it later.

### D4: Incremental by the remote's own clock

Jira: JQL `updated >= "<cursor>" ORDER BY updated ASC`, cursor in the source's time zone, minus one minute of overlap. Tempo: `updatedFrom=<date>`. The cursor advances only after a complete fetch (REQ-017). The overlap re-reads a few objects; the hash mapping makes them no-ops.

### D5: Soft delete

Jira has no delete feed. A weekly reconcile lists the issue ids per project and marks a case whose issue is gone with status `removed-in-jira`. A worklog Tempo no longer returns for its period is marked likewise on the TimeEntry.

### D6: Rate limits

Both sources carry `pace` (4 calls per second, as the importer) and the engine honours `Retry-After` on 429. A run logs counts per object kind, never field values.

## Risks

- An expired Jira token looks like an empty Jira. Mitigated by D2: the run stops before syncing when the probe fails.
- Two writers during January (importer reruns and the sync). Mitigated by D3: both upsert the same ids.
