# Tasks: jira-attachments

- [ ] 1. Measure the total attachment volume per project first and report it on integriq#5245 (cloud disk), moved to the follow-up story
- [x] 2. Sub-flow `jira-issue-attachments` called from `jira-issue-upsert`
- [x] 3. Rewrite `[media:<id>]` references
- [ ] 4. Backfill existing cases, moved to the follow-up story (integriq#5584): the sliced `jira-attachments-backfill` flow is written; running it on cloud.conduction.nl and comparing the counts per project with Jira is left
- [x] 5. Keep the Jira attachment id on a `jira-attachments` contract, not on the file, and retry a download that saved no file (`requireSaved`)
