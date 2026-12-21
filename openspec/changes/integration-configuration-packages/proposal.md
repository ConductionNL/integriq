# integration-configuration-packages

## Why

The Jira, Tempo and GitHub syncs leave integriq's code and become configuration that runs as flows (plan `integrations-as-flow-configuration`, work package 6). The generic capabilities land in work packages 1 to 5. This change ships what uses them: two configuration packages, the step that moves the old settings into them once, the tests that prove the packages write what the hand-written code writes, and the Newman collections WP7 runs on the local stack.

Nothing in this change is code for one provider. The packages are data, the organisation's own values live in an overlay outside this repository, and the settings migration reads a plan that ships with each package.

## What changes

- **`configurations/atlassian-jira-tempo/`.** Sources `jira-cloud` and `tempo-cloud` (with their webhook registration), eight synchronizations, 26 mappings and 15 flows: the issue poll and webhook feeding one upsert sub-flow, comments and watchers, relations, Tempo worklogs and leave, the weekly reconciles, CRM leads and tickets, strippenkaart pools and drawdowns, and the daily webhook check. Organisation values (case type and status uuids, custom field ids, project keys, the Tempo account attribute, the user map) are empty here and come from an overlay that replaces the `jira-tempo-settings` mapping and overrides the JQL of the synchronizations.
- **`configurations/github-issues/`.** Source `github-api`, the `github-issues` synchronization, 13 mappings and 7 flows for the two-way issue sync: poll and webhook inbound with a three-way field merge, outbound write-back on case change and on a public note (each ignoring the flow that wrote the change), publishing with the content scrub in block mode, a sender filter so the app's own comments do not come back, and the organisation webhook check for the token route. The README explains the GitHub App route and the token route and when to pick which.
- **`MigrateSyncSettingsToConfiguration`.** A repair step that reads each package's `app-config-migration.json`, copies the listed app-config values once into the package's configuration objects, and removes the old keys only after the flow the plan names has run successfully.
- **Parity tests.** The package mappings run through OpenRegister's real mapping engine against the synthetic fixtures of the hand-written classes and must give the same payloads, uuids included. They go with those classes in WP7.
- **Newman.** A dry run, a real run and an idempotence run (second run all unchanged) for each package, against recorded synthetic answers.

## Out of scope

- The generic capabilities themselves (WP1 to WP5) and the local integration (WP7).
- The organisation overlay; it lives in the private repository `ConductionNL/jira-migration` under `integriq-config/`.
