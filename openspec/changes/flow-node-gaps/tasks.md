## 1. The cursor moves when the run succeeds (finding 18)

- [x] 1.1 `IncrementalCursor::highWatermark()`; the legacy run delegates to it
- [x] 1.2 `IncrementalCursorLedger`: propose per run and key, settle on the run's end, never back
- [x] 1.3 `FlowRunCursorListener` on `FlowRunTerminalEvent`
- [x] 1.4 `source-paginate` proposes after a read, holds on a failed read, nothing in a dry run
- [x] 1.5 Schema fields `cursorWatermarks`, `pendingCursorRun`, `pendingCursor`
- [x] 1.6 PHPUnit: `IncrementalCursorLedgerTest`, `FlowRunCursorListenerTest`, `SourcePaginateNodeTest`
- [x] 1.7 A contract match that leaves an item with an origin id out holds the run's cursors (`ContractCursorHold`, `IncrementalCursorLedger::holdRun`), found by the real Jira run (iafc item 18)
- [x] 1.8 A completed run whose object writes failed holds the run's cursors (`FlowRunCursorListener` reads OpenRegister's failed-write count, openregister `flow-run-failed-writes`), iafc item 18's OpenRegister half

## 2. Variables and a cursor key per read (finding 19)

- [x] 2.1 `SourceReadScope` through `fetchSourcePage()`; variables render the endpoint and query, also on a full synchronization
- [x] 2.2 `source-paginate` `variables` and `cursorKey`, rendered per item
- [x] 2.3 PHPUnit: many repositories in one step, a key's own watermark

## 3. Dry-run participation (iafc item 2, after openregister #16633)

- [x] 3.1 `IFlowReadOnly` on apply-mapping, contract-match, source-paginate and source-probe
- [x] 3.2 `IFlowWriteSimulation` on source-call (GET/HEAD performed, other methods skipped), contract-commit (plans, commits nothing) and contract-merge (no audit write)
- [x] 3.3 contract-match claims and saves no contract in a dry run (`ContractTargetSecurer::startPage(dryRun)`)
- [x] 3.4 `FlowNodeSupport::isDryRun()` asks `FlowRunMode::isDryRun()`; stubs for the three OpenRegister classes
- [x] 3.5 PHPUnit: `DryRunParticipationTest`, and a dry-run test per writer and for the securer

