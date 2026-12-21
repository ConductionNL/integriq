## 1. The cursor moves when the run succeeds (finding 18)

- [x] 1.1 `IncrementalCursor::highWatermark()`; the legacy run delegates to it
- [x] 1.2 `IncrementalCursorLedger`: propose per run and key, settle on the run's end, never back
- [x] 1.3 `FlowRunCursorListener` on `FlowRunTerminalEvent`
- [x] 1.4 `source-paginate` proposes after a read, holds on a failed read, nothing in a dry run
- [x] 1.5 Schema fields `cursorWatermarks`, `pendingCursorRun`, `pendingCursor`
- [x] 1.6 PHPUnit: `IncrementalCursorLedgerTest`, `FlowRunCursorListenerTest`, `SourcePaginateNodeTest`

## 2. Variables and a cursor key per read (finding 19)

- [x] 2.1 `SourceReadScope` through `fetchSourcePage()`; variables render the endpoint and query, also on a full synchronization
- [x] 2.2 `source-paginate` `variables` and `cursorKey`, rendered per item
- [x] 2.3 PHPUnit: many repositories in one step, a key's own watermark
