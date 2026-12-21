# Source-call paging, list paths in the content scrub, and refused items on the contract

## Why

Building the Jira/Tempo and GitHub configuration packages (integriq #4995) as flows showed three gaps (engine findings 20, 25 and 27 of `integrations-as-flow-configuration`):

- `source-call` makes one request. Comments and worklogs were read with `maxResults: 5000` and hope.
- A mapping or filter that refuses an item can only drop it. The contract never learns why, and the next run does not retry it.
- `content-scrub` takes scalar paths only. The packages listed `comments.0.body` to `comments.99.body`, so the 101st comment went out unscrubbed.

## What changes

- **source-call `paginate`.** `{mode, resultsPath, maxPages, ...}` with the modes `offset` (`offsetParam`, `totalPath`, `pageSize`), `page` (`pageParam`, `pageSize`), `bodyToken` (`pageTokenPath`, `pageTokenParam`, `lastPagePath`, `paginationIn`, as on a synchronization), `linkHeader` and `nextLink` (`nextPath`). Every next page goes through the same source and is checked against its location; a next link on another origin is not followed. The entries of every page are joined at `resultsPath` in the first page's body, so later steps read one list; `pagination` on the result says how many pages, how many entries, and whether the read was complete (`max_pages_reached`, `next_page_off_origin`, `repeated_page`). A failed next page fails the step under its `onError` policy, never a shortened list.
- **Refused items.** An item carrying `_rejected: {reason}` is refused. `apply-mapping` puts it there when a mapping answers `{"_rejected": {"reason": "..."}}` (OpenRegister's mapping `fail()`, WP14), adding the mapping and the step, and does not place the mapped result. A flow can set it on a branch a filter or route sends refused items to. `contract-commit` does not commit a refused item and records `Rejected: <reason>` as the contract's `lastError`, which lists it in `{{ retryOriginIds }}` for the next run.
- **content-scrub list paths.** A `*` segment (`comments.*.body`, `threads.*.replies.*.body`) reaches every element, with no cap.

## Impact

- New: `SourceCallPager`.
- Changed: `SourceCallNode` (config key `paginate`), `ApplyMappingNode`, `ContractRecordFields`, `ContractCommitNode`, `ContentScrubNode`, `FlowNodeSupport` (`REJECTED_KEY`, `rejectionOf()`).
- The item shape `_rejected: {reason}` is the contract with OpenRegister's mapping `fail()` (WP14).
