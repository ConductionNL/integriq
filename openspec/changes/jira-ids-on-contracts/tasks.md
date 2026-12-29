# Tasks: jira-ids-on-contracts

- [x] 1. `jira-issue-facts` computes the browse address as `url`; the upsert's commit step stores `facts.key` and `facts.url` on the contract
- [x] 2. `jira-issue-to-case` stops writing `externeSleutel`, `issueUrl`, `originSystem`, `originIdentifier` (the `identifier` stays the issue key, see the proposal)
- [x] 3. Mapping function `contractLinks(targetId)`; the case-to-Jira, note, Tempo and reconcile mappings read the key from the contract, with the old fields as fallback for unmigrated cases
- [x] 4. `case-to-github-issue` blocks a case that is the target of another synchronization's contract
- [x] 5. `occ integriq:contracts:adopt-case-jira-ids` (dry run unless `--apply`) moves the ids of existing cases
- [x] 6. Tests per scenario through OpenRegister's mapping engine, and unit tests of the migration
- [ ] 7. Run the migration on cloud (coordinator), then remove the fallbacks in a follow-up
- [ ] 8. Notes: decide the Jira comment id (`jiraCommentId`, `externalId`) separately
