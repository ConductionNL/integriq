# Proposal: adopt-external-references

## Why

Ruben decided on 26 Dec 2026 that core objects keep no outside reference: integriq's contracts hold every external id (integriq#5294). The packages stopped writing those ids in #5298, #5299 and #5300, but the cases and time entries written before still carry them. Two migrations already exist, each with its own command and counts (`adopt-case-jira-ids`, `adopt-case-github-ids`); the Tempo worklog id on time entries had none. Whoever cleans an instance needs one command that does all of it and reports per schema.

## What changes

- `occ integriq:contracts:adopt-external-refs` runs every migration in one go: the Jira ids and the GitHub ids on dossiq cases, and the Tempo worklog id (`sourceRef`) on humaniq time entries.
- It prints one line per schema: how many objects it changes (or, with `--dry-run`, would change), how many had no contract, and how many failed. It exits 1 when any object failed.
- A new `TimeEntryTempoRefsMigration` moves `sourceRef` onto the entry's `tempo-worklogs` contract: an existing contract gains it as `originKey` where it holds none, an entry without a contract (created in cloud and written to Tempo before #5300) gets one (origin the worklog, target the entry), and the entry is saved silently without `sourceRef`.
- The command knows which counts of each migration mean changed and without a contract; the two case migrations and their own commands stay as they are. Reading and saving pages of objects and finding a synchronization's contracts sit in a small shared `ContractMigrationStore`.
- A run that finds nothing left changes nothing, so a second run reports zero changes.

## Out of scope

- Notes: the comment ids on synced notes move with integriq#5744, which brings its own migration; it joins this command when it lands.
- pipelinq leads and tickets keep their own command (`adopt-crm-jira-ids`), because it needs the Jira site address.
- Running it on cloud.conduction.nl is left to Ruben or the coordinator.
