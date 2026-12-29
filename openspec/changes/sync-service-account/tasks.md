# Tasks: sync-service-account

- [x] 1. Repair step `EnsureSyncServiceAccount` creates the group and the user when missing and enrols the user in `integriq-sync` and OpenRegister's service-account group
- [x] 2. The step is declared in `<install>` and `<post-migration>`
- [x] 3. `unassignedOwner` defaults to `integriq-sync` in `jira-tempo-settings` and `github-issues-settings`
- [x] 4. Unit tests: creates when missing, no-op when present, only a missing membership, the configured service group, no password in the output
- [x] 5. The package READMEs describe the account and the grant `runAs` needs
- [ ] 6. After openregister#17040: an administrator gives the standing grant over `integriq-sync` on cloud and sets `runAs` on the sync flows (coordinator)
