# Tasks: integration-configuration-packages

- [x] 1. `configurations/atlassian-jira-tempo/`: sources, synchronizations, mappings and flows (WP6 task 6.1). Verify: `ConfigurationPackagesTest`, `JiraTempoPackageParityTest`, `CrmStrippenkaartPackageParityTest`.
- [x] 2. `configurations/github-issues/` with both auth routes (task 6.2). Verify: `ConfigurationPackagesTest`, `GitHubIssuesPackageParityTest`.
- [x] 3. Settings migration repair step and the packages' migration plans (task 6.4). Verify: `MigrateSyncSettingsToConfigurationTest`.
- [x] 4. Newman collections: dry run, real run, idempotence (task 6.5). Verify: WP7 runs them on the local stack once WP1 to WP5 are installed.
- [x] 5. Docs (task 6.6): `docs/features/configuration-packages.md`.
- [ ] 6. WP7: import both packages with the overlay on the local stack, run the Newman collections, then delete the hand-written classes and these parity tests.
