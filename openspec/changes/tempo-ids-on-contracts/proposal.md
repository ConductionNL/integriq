# Proposal: tempo-ids-on-contracts

## Why

Ruben decided on 26 Dec 2026 that humaniq, dossiq and the other core objects keep no outside reference: the integriq contracts hold every external id. A humaniq time entry still carries `sourceRef`, the Tempo worklog id, so replacing Tempo would change a core record. The `tempo-worklogs` contract already links each worklog (origin id) to its entry (target id).

## What changes

- `tempo-worklog-to-time-entry` writes no `sourceRef`.
- `tempo-reconcile` reads the `tempo-worklogs` contracts a page at a time and marks the entry each contract targets, instead of reading entries by `sourceRef`.
- `tempo-worklog-outbound` reads the worklog id from the entry's contract, and saves the id of a new worklog on a contract (origin the worklog, target the entry) instead of stamping the entry.
- An entry an inbound sync wrote that has no contract is one part of a split worklog, and is not written back.
- Decision (Ruben, 26 Dec 2026): ids derived from an outside id (`employeeId`, `projectId`, the entry uuid) stay as stable internal ids. They keep writes idempotent without a lookup and reveal nothing readable about the source.

## Out of scope

The Jira side (cases, notes) and the GitHub side of the parent story integriq#5294.
