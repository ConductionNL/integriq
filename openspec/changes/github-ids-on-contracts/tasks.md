# Tasks: github-ids-on-contracts

- [x] 1. `github-issue-facts` computes `key` and `url`; the inbound commit step stores them on the contract
- [x] 2. The two contract directions of `github-issues`: `contractExternalId` and `contractObjectId` read both (#5297 settled it for `ContractLinks`)
- [x] 3. Inbound finds the case and the parent case through the contract; outbound and the publish guard read it, with the old field as fallback
- [x] 4. `github-issue-to-case`, `github-story-to-case`, `github-publish-outcome`, `github-merge-apply`, `github-case-changes`, `IssueCaseMapper` and `PublishCaseMapper` stop writing the fields
- [x] 5. Migration `occ integriq:contracts:adopt-case-github-ids [--apply]`
- [x] 6. Tests per scenario through OpenRegister's mapping engine
