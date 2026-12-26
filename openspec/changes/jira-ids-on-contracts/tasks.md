# Tasks: jira-ids-on-contracts

- [x] 1. `jira-issue-facts` computes the browse address as `url`; the upsert's commit step stores `facts.key` and `facts.url` on the contract
- [ ] 2. `jira-issue-to-case` and `JiraIssueCaseMapper` stop writing `externeSleutel`, `issueUrl`, `originSystem`, `originIdentifier`
- [ ] 3. `JiraReconcile` and the case-to-Jira mappings read the key through `ContractLinks` (#5297)
- [ ] 4. Decide the comment id (see the open point), then `jira-comment-to-note` and `CommentParts` follow
- [ ] 5. `JiraCaseTypes` drops the `externeSleutel` and `issueUrl` property ids
- [ ] 6. Tests per scenario
