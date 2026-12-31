---
kind: code
depends_on: [jira-tempo-sync, issue-tracker-sync]
status: plan-for-approval
---

# Proposal: integrations-as-flow-configuration

## Summary

The Jira/Tempo sync, the GitHub two-way issue sync, their webhooks and the GitHub App setup stop being hand-written PHP in integriq. They become **configuration packages** that run as **OpenRegister flows**: sources, mappings, synchronisations (as the read/contract configuration the flow nodes name) and flow graphs, imported and exported with `integriq:config:import` / `config:export`. What remains in code is generic, named by what it does, and usable for any issue tracker, time tracker or webhook provider. Every run is a flow run that an admin can open: which node, which input, which output, which error.

The provider-specific webhook schemes that openregister#16509 put in OpenRegister's credential broker (`github`, `jira`, `tempo`) move out. OpenRegister keeps one generic opening: its flow webhook trigger verifies an HMAC signature described as data (algorithm, header, prefix, encoding, signed content, timestamp header, secret selector) against a broker credential, so the secret never leaves OpenRegister.

## Why

- Ruben, 21 Dec 2026: "base it on integriq" never meant custom code in integriq. About 140 provider-specific classes (81 in `Service/JiraTempoSync`, about 45 in `Service/IssueTrackerSync`, 20 in `Service/GitHubApp`) violate ADR-022 (apps consume OpenRegister abstractions), ADR-031 (schema-declarative business logic) and dec 182 (procedures are configuration, code is generic, named by what it does).
- The Jira sync cannot be followed today: a run is one info log line (`jira-tempo-sync.run`) that a default instance never logs, there is no per-object contract and nothing shows in the integriq UI. The cloud migration of Jira waits on this.
- Ruben's execution decision (21 Dec): the **new flow engine** runs these syncs, not the legacy synchronisation runner and not a background job. The sync is the real-world test of the flow engine; every gap it shows is fixed generically in the engine (design.md, "Flow engine findings").
- OpenRegister 2.2.0-beta.5 carries provider names in the broker. It does not go to cloud; the refactor ships in the next OpenRegister beta.

## What changes

- **Two configuration packages** in `configurations/`: `atlassian-jira-tempo/` and `github-issues/`, each with `sources/`, `mappings/`, `synchronizations/`, `flows/` and a README. They carry no value of any organisation. Conduction's own values (projects, custom field ids, case type and status uuids, the user map, Tempo account attributes) are an **overlay package** imported on top, kept outside integriq.
- **Generic integriq capabilities** (spec `flow-sync-steps`, `source-webhooks`, `source-management` delta): body-token and Link-header paging, a cursor with overlap and retry ids, `uuidFor` with a caller namespace, format converters (ADF to markdown and text), text chunking and quantity splitting functions, a content-scrub node over the existing OutboundContentGuard detectors, a webhook-registration lifecycle on a source, a three-way field merge on the contract, a contract `lastError`, a signed-JWT token exchange as source authentication, a provider app registration flow driven by configuration, and the `probeEndpoint` fix in `integriq:source:test`.
- **Generic OpenRegister flow-engine capabilities** (a companion change in openregister, listed in design.md): a dry run that executes reads and simulates writes, object-write `keep` (fields kept on update), semantic unchanged detection and outcome counts, an object-note node and an object-follow node, an aggregate node and an anti-join node, `object.noteAdded` as trigger event, own-write suppression on object triggers, a webhook trigger with a verification profile, GET challenge answers and a configurable delivery id, extensible JSONLogic operators, and flows carried by integriq's configuration export.
- **OpenRegister broker refactor**: remove the named schemes and `resolveForSystemOperation`; keep only an internal `verifyHmac` that the flow webhook trigger calls.
- **Removal**, after the parity gate passes: `JiraTempoSyncJob`, `JiraReconcileJob`, `IssueTrackerPollJob`, `IssueWriteBackJob`, `Service/JiraTempoSync/**`, `Service/IssueTrackerSync/**`, `Service/GitHubApp/**`, the three provider webhook controllers, `SessionlessCredentials`, and the app-config keys `jira_tempo_sync*` and `issue_tracker_sync*` (migrated by a repair step).
- **Also fixed** (lane brief, laptop dry run 21 Dec): source test uses `probeEndpoint`/`probeExpect`; the `jira-cloud` template links its API token credential and the Edit source form shows the username; run counts are visible as flow runs; a frozen case `identifier` is kept on update and counted as `updated`.

## Capabilities

### New capabilities

- `flow-sync-steps`: generic flow nodes and mapping functions that a sync configuration needs.
- `source-webhooks`: inbound signature profile and outbound registration lifecycle as source configuration.

### Modified capabilities

- `source-management`: probe in the CLI test, paging styles, signed-JWT token exchange.
- `jira-tempo-sync`: delivered as a configuration package running as flows; the code requirements are removed.
- `issue-tracker-sync`: delivered as a configuration package running as flows.
- `github-app-connection`: a provider app registration flow driven by configuration; GitHub becomes a template.

## Impact

- integriq: about 15,000 lines removed, about 3,000 generic lines added (estimate), two configuration packages.
- openregister: a companion change (`flow-engine-sync-readiness` and `credential-broker-webhook-verification`), shipped in the beta after 2.2.0-beta.5.
- dossiq: `docs/user-guide/admin/05-connect-jira.md` steps 4 to 7 point at flow runs.
- Admins: the Jira and GitHub settings screens are replaced by the source, synchronisation and flow screens.

## Out of scope

- Writing to Jira or Tempo (one direction only).
- The intake webhook connections (ROD, OSO, UWLR, Verzuimloket, IWMO) on `WebhookSignatureService`: they move to signature profiles in a later change; this change only makes the profile format available.
