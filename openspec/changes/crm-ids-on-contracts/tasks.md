# Tasks: crm-ids-on-contracts

- [x] 1. `crm-issue-facts` computes the browse address; the upsert's commit step stores `originKeyPosition`/`originUrlPosition`
- [x] 2. `crm-issue-to-lead` and `crm-issue-to-ticket` stop writing the Jira fields
- [x] 3. Lookups read `contractLinks()` (none exist in the CRM flows; nothing to change)
- [ ] 4. Migration command (dry run by default)
- [ ] 5. Tests per scenario (scenario 1 written, run needs the Nextcloud mapping engine; scenario 3 with the migration)
