## 1. source-call paging (finding 20)

- [x] 1.1 `SourceCallPager`: offset, page, body token, Link header, next link; same-origin check; page limit; repeated request
- [x] 1.2 `paginate` on `source-call`, validated at save
- [x] 1.3 PHPUnit: `SourceCallNodePagingTest`

## 2. Refused items reach the contract (finding 25)

- [x] 2.1 `_rejected` from a mapping result, placed by `apply-mapping`
- [x] 2.2 `contract-commit` records `Rejected: <reason>` as `lastError` and does not commit
- [x] 2.3 PHPUnit: `ApplyMappingNodeTest`, `ContractCommitNodeTest`

## 3. content-scrub list paths (finding 27)

- [x] 3.1 `*` segments expanded per item, no cap
- [x] 3.2 PHPUnit: 150 comments, nested lists
