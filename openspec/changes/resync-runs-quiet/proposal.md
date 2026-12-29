# Proposal: resync and backfill runs notify nobody

## Why
A resync of the 8,969 Jira cases on cloud would fire dossiq's `caseAssigned` for every case with an assignee, about 3,800 notifications for 8 people. GitHub backfills do the same. Ruben decided (28 Dec 2026): "sync and resync may, as a flow, declare whether or not they suppress events; for resync and import it is illogical, but for a regular hourly sync you do want to send a notification for example." OpenRegister now lets a flow or one run declare `suppressEvents` (openregister#20690).

## What changes
- `jira-reconcile`, `tempo-reconcile` and `jira-attachments-backfill` declare `suppressEvents: true` on their trigger: every run is quiet.
- The regular polls (`jira-issues-poll`, `tempo-worklogs-poll`, `crm-poll`, `github-issues-poll`), the webhooks and the upsert sub-flows declare nothing, so the regular sync keeps notifying.
- A resync through a poll is one run started by hand with `{"context": {"suppressEvents": true}}`. The READMEs say so in the resync steps (Jira step 11, Tempo step 12, GitHub backfill).

## Echo
A quiet write starts no object-triggered flow, so a resync cannot send cases back to Jira or GitHub. That closes two gaps in the `ignoreWritesFrom` lists for a resync: `jira-issue-relations` writes cases and no outbound trigger lists it, and `github-case-publish` lists no writer at all. The regular sync still relies on `ignoreWritesFrom`.
