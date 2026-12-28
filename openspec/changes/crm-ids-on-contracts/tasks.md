# Tasks: crm-ids-on-contracts

- [x] 1. `crm-issue-facts` computes the browse address; the upsert's commit step stores `originKeyPosition`/`originUrlPosition`
- [x] 2. `crm-issue-to-lead` and `crm-issue-to-ticket` stop writing the Jira fields
- [x] 3. Lookups read `contractLinks()` (none exist in the CRM flows; nothing to change)
- [x] 4. Migration command `occ integriq:contracts:adopt-crm-jira-ids [--site=...] [--apply]` (dry run by default)
- [x] 5. Tests per scenario (mapping and flow tests need the Nextcloud mapping engine and run in CI; the migration has its own unit tests)
