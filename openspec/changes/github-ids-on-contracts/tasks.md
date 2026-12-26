# Tasks: github-ids-on-contracts

- [x] 1. `github-issue-facts` computes `key` and `url`; the inbound commit step stores them on the contract
- [ ] 2. Settle the two contract directions of `github-issues` with #5297 (see the open point)
- [ ] 3. `OpenRegisterIssueCaseStore`, `CaseChangeDetector`, `PublishCaseMapper` and `IssueCaseFields` read through `ContractLinks`
- [ ] 4. `github-issue-to-case`, `github-story-to-case`, `github-publish-outcome`, `github-merge-apply` stop writing the fields (together with task 3)
- [ ] 5. Tests per scenario
