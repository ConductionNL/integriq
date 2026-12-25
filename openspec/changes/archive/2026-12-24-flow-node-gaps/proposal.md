# Flow-node gaps found by the configuration packages

## Why

Building the Jira/Tempo and GitHub configuration packages (integriq #4995) as flows showed that `source-paginate` never moved the incremental cursor: only the legacy `synchronize()` wrote `cursorWatermark`, so every poll read again from `backfillFrom` (engine finding 18 of `integrations-as-flow-configuration`). The packages also could not take a project list, a time zone or a repository from settings, and GitHub needed one synchronization per repository (finding 19).

## What changes

- **The cursor moves when the run succeeds.** A `source-paginate` read of an incremental synchronization proposes, for its flow run, the highest `cursorField` value it read. The proposal is stored on the synchronization (`pendingCursorRun`, `pendingCursor`). When the run ends (OpenRegister's `FlowRunTerminalEvent`), a completed run applies it and any other end drops it. A read that failed, stopped at the source's page limit or never reached its last page holds the cursor for the rest of the run. A dry run, and a step outside a run, propose nothing. In a cursor loop (page-at-a-time) every page proposes and only the last page completes the read. A watermark never moves back.
- **Variables and a cursor key per read.** `source-paginate` takes `variables` (an object rendered per input item, reaching the synchronization's endpoint and query as `{{ variables.<name> }}`) and `cursorKey` (rendered per item). A non-empty key reads and advances its own watermark in `cursorWatermarks`, so one synchronization serves many repositories or projects: explode the list into items, then read once per item.
- `IncrementalCursor::highWatermark()` is the one place the watermark is taken from records; the legacy run uses it too.

## Impact

- New: `IncrementalCursorLedger`, `CursorRead`, `SourceReadScope`, `SourcePaginateCursor`, `FlowRunCursorListener`.
- Changed: `fetchSourcePage()` takes an optional `SourceReadScope`; `SourcePaginateNode` config gains `variables` and `cursorKey`; the synchronization schema gains `cursorWatermarks`, `pendingCursorRun`, `pendingCursor` (register 1.2.5).
- Requires OpenRegister's `FlowRunTerminalEvent` (on main). Builds on `source-paginate-page-at-a-time` (#4992).
