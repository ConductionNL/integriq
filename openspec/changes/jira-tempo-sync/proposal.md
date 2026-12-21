---
kind: code
depends_on: []
---

# Proposal: jira-tempo-sync

## Summary

integriq keeps Nextcloud in step with an issue tracker and a time-tracking system, read-only, every 15 minutes. Jira Cloud is the first issue-tracker adapter and Tempo Cloud the first time-tracking adapter. Issues and comments become dossiq Issue cases, worklogs and leave become humaniq records, the CRM, BEHEER and ISO projects become pipelinq records, and strippenkaarten become shillinq records once their mapping exists.

## Why

- Conduction's Jira and Tempo data loads into a local test instance and then into the production instance. During January both must stay in step with Jira until the hub has shown it works and Jira can be dropped.
- The historical load is the validated Python importer in ConductionNL/jira-migration (`importer/pipelines/*`), loaded from the dump of 24 Aug 2026. Nothing fills the gap since then, and nothing keeps the instances current.
- A second writer that invents its own ids would duplicate every object the importer made. The sync has to land on the importer's own ids.

## What integriq already has

- Paged sources with a cursor that only advances after a complete fetch (REQ-016, REQ-017), and test runs that make no writes (REQ-011).
- Brokered, inject-only credentials resolved at call time (REQ-SBC-001, `BrokeredCallService`), with the `generic-basic` and `generic-bearer` providers in OpenRegister.
- A per-source probe path, `configuration.probeEndpoint` (passwork-source).
- Outbound pacing per source (`pace`, sources-outbound-rate-limit-pacing).

## What Changes

- **Source templates** `jira-cloud` and `tempo-cloud`, shipped disabled, holding no value of any organisation. Jira authenticates with HTTP Basic: the e-mail address stays readable in `configuration.authentication.username`, the API token is a `generic-basic` broker credential. Tempo authenticates with a `generic-bearer` broker credential.
- **A probe that cannot be fooled**: an expired Jira token answers `/rest/api/3/myself` with 404 and every search with an empty page, never 401. The Jira probe passes only when the body carries an `accountId`.
- **Search through `/rest/api/3/search/jql`** with `nextPageToken`; `/rest/api/3/search` answers 410.
- **Incremental synchronisations** on `updated >= <cursor>` (Jira JQL) and `updatedFrom` (Tempo), every 15 minutes, dry run first.
- **Deterministic ids** identical to the Python importer: UUIDv5 in the URL namespace over `jira:<kind>:<id>`.
- **Soft deletes**: an issue gone from Jira gets the status "removed in Jira"; nothing is hard-deleted.
- **One direction only**: Jira and Tempo are read, never written.
- **Docs**: "Keep Nextcloud in sync with Jira and Tempo".

## Capabilities

### New Capabilities

- `jira-tempo-sync`: read-only incremental sync from an issue tracker and a time-tracking system into dossiq, humaniq, pipelinq and shillinq, with Jira Cloud and Tempo Cloud as the first adapters.

### Modified Capabilities

None. The sync uses the synchronization engine (REQ-011, REQ-016, REQ-017) and brokered credentials (REQ-SBC-001) as they are.

## Impact

- Two register.d fragments: the source templates, and later the mappings, synchronisations and jobs.
- `lib/Service/JiraTempoSync/`: the id derivation and the Jira probe check.
- No new database tables (ADR-001, ADR-022).
- Every run logs counts, never values (ADR-005).

## Out of scope

- Writing back to Jira or Tempo.
- Attachments: links only, as in the importer.
- The two-way GitHub sync, which is `issue-tracker-sync`.
