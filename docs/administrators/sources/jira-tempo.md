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

Every synchronisation can run as a test first, which fetches and maps but writes nothing. Run each one as a test, check the counts in the run log (the log holds counts, never values), and then enable its job. The jobs run every 15 minutes and pick up what changed in Jira (`updated`) and Tempo (`updatedFrom`) since the last complete run. The first run starts from the end of the dump, 24 August 2026.

An issue that disappears from Jira is not deleted in Nextcloud: its case gets the status *removed in Jira*.

## 5. Switch off once Jira is dropped

When the hub has proven itself and Jira is cancelled:

1. Disable the jobs, then the `jira-cloud` and `tempo-cloud` sources.
2. Delete the two credentials from the credential broker, and revoke the tokens in Atlassian and Tempo.

The cases and hours stay; only the sync stops.
