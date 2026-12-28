# Resync and backfill flows run without notifying

## Why
A resync of thousands of Jira cases or Tempo worklogs fires a notification or an echo for every record. OpenRegister lets a flow declare `suppressEvents` (ConductionNL/openregister#20690), so the flows that only repair or re-import data can write quietly while the scheduled sync keeps notifying.

## What changes
- `jira-reconcile`, `tempo-reconcile` and `jira-attachments-backfill` declare `suppressEvents: true` on their trigger step.
- The scheduled polls (`jira-issues-poll`, `tempo-worklogs-poll`, `crm-poll`, `github-issues-poll`) declare nothing and keep notifying.
- The package README says how to start a resync by hand with `context.suppressEvents: true`.

## Impact
Flow JSON, README, one unit test. No behaviour change on an OpenRegister that does not know the key.
