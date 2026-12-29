# Tasks: jira-ids-on-contracts

- [x] 1. `jira-issue-facts` computes the browse address as `url`; the upsert's commit step stores `facts.key` and `facts.url` on the contract
- [x] 2. `jira-issue-to-case` stops writing `externeSleutel`, `issueUrl`, `originSystem`, `originIdentifier` (the `identifier` stays the issue key, see the proposal)
- [x] 3. Mapping function `contractLinks(targetId)`; the case-to-Jira, note, Tempo and reconcile mappings read the key from the contract, with the old fields as fallback for unmigrated cases
- [x] 4. `case-to-github-issue` blocks a case that is the target of another synchronization's contract
- [x] 5. `occ integriq:contracts:adopt-case-jira-ids` (dry run unless `--apply`) moves the ids of existing cases
- [x] 6. Tests per scenario through OpenRegister's mapping engine, and unit tests of the migration
- [ ] 7. Run the migration on cloud (coordinator), then remove the fallbacks in a follow-up
- [x] 8. Notes: decide the Jira comment id (`jiraCommentId`, `externalId`): a contract per synced comment (Ruben, 28 Dec 2026, option A)
- [x] 9. `jira-comments` synchronization in the package
- [x] 10. `jira-issue-children`: a `jira-comments` contract per comment part before the note step; skip a committed, unchanged one; commit the contract with the note as target
- [ ] 11. `jira-comment-to-note` stops writing `jiraCommentId` and `originalAuthorId`; the note step stops writing `externalId` and `metadata.originalAuthorId`
- [ ] 12. `jira-note-outbound` links the comment it posts to its note through a `jira-comments` contract (done), and stops stamping `externalId` on the note once the note step updates by note id
- [x] 13. `occ integriq:contracts:adopt-note-jira-ids [--apply]` links existing synced notes to `jira-comments` contracts, modelled on `CaseJiraIdsMigration`
- [ ] 14. Once every note has its contract: drop `externalId`, `jiraCommentId` and `metadata.originalAuthorId` from the note writes, and clear them from existing notes
