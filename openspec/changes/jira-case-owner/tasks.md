# Tasks

- [x] 1.1 `jira-issue-upsert`: the case write passes `owner: ["{{facts.behandelaar}}", "{{facts.melder}}"]`; OpenRegister takes the first that names an existing account
- [x] 1.3 Verify a plain resync stamps `originSystem` on a case written before the marker (no skip rule, origin not kept)
- [x] 1.4 README: ownership, the right the run account needs, the minimum OpenRegister and the resync
- [x] 1.5 Tests: `JiraCaseOwnerTest` through OpenRegister's real mapping engine
- [ ] 1.6 After release: reset the `jira-issues` cursor on cloud and run `jira-issues-poll`; report owners and the count of Jira cases without `originSystem` (zero)
