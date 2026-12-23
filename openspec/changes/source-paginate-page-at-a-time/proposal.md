# source-paginate reads one page at a time

## Why

`source-paginate` delegated to `getAllObjectsFromApi()`, which reads every page of the source inside one call and returns one flat list. The flow run showed one step, a page log the run page could not render (`sourcePageLog`), and the step held the whole source in memory before anything was mapped or written (engine finding 5 of `integrations-as-flow-configuration`). Ruben asked (21 Dec 2026) for paging that is page-at-a-time, with every page of a sync visible and inspectable in the flow run.

The state that knows where the next page starts was private to `SynchronizationService`, so no flow step could read one page and continue later.

## What changes

- **A public page seam.** `SynchronizationServiceInterface::fetchSourcePage(synchronization, cursor)` reads ONE page and answers its objects, its number and endpoint, whether it failed (with the status), whether the read is still complete, and `next`: the cursor of the page after it, or null. The cursor is plain JSON and carries only what paging changes (page number, next URL, page token, announced page count, the incremental watermark of the read), never the request's headers or configured query. It speaks every paging style the full read speaks: page number and offset, `next` link and `nextPath`, body token (in the query or the body) and `Link` header. A JSONL batch, a source without pagination and a mocked source are read whole, as one page.
- **source-paginate reads one page at a time.** Standing alone it reads page after page through the seam until there is no next page, a page fails, or `sourceConfig.maxPages` is reached; a failed page ends the read as incomplete and keeps the pages before it. Inside `openregister.iterate` with `paging: cursor` it reads ONE page per pass from the loop's cursor and tells the loop where the next page starts; its items say the read is complete only on the last page, and a failed page ends the loop and fails the step under its `onError` policy.
- **Every page is a sub-step.** Each page read is recorded as a sub-step of the step ("Source page n": page number, endpoint, object count, failure, duration), through OpenRegister's step report. This replaces the `sourcePageLog` report key.
- Emitted items carry `sourcePage`, the source page their objects came from.

## Impact

- New: `lib/Service/Synchronization/SourcePageCursor.php`, `lib/Flow/SourcePageTrace.php`, `lib/Flow/SourcePaginateRead.php`.
- Changed: `SynchronizationService` (`fetchSourcePage()` and its helpers; `getAllObjectsFromApi()` shares the request preparation), `SynchronizationServiceInterface`, `PageNavigation` (the body-token reader and writer split so a cursor can carry the token), `SourcePaginateNode`.
- Report shape: `report.sourcePageLog` is gone; the pages are `report.substeps`. `report.fetch` is unchanged.
- Requires OpenRegister with `flow-run-substeps-and-paging` for sub-steps and cursor paging. On an OpenRegister without them the step reads page by page as above and records no sub-steps.
- Builds on `source-sync-generics` (the paging styles).
