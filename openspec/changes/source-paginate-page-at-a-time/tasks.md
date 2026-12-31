## 1. The page seam

- [x] 1.1 `SourcePageCursor`: page, next URL, token, announced page count, watermark; JSON in and out
- [x] 1.2 `SynchronizationService::fetchSourcePage()` on the interface; request preparation shared with `getAllObjectsFromApi()`
- [x] 1.3 Page number and offset, `next` link, body token (query and body), `Link` header; a failed page, an off-origin link, a `rel="last"` count, the watermark kept across pages; whole reads as one page
- [x] 1.4 PHPUnit: `SynchronizationFetchSourcePageTest`

## 2. source-paginate

- [x] 2.1 Standing alone: page after page through the seam, `sourceConfig.maxPages`, a failed page ends the read incomplete
- [x] 2.2 In a cursor loop: one page per pass, the loop told the next cursor, complete only on the last page, a failed page fails the step
- [x] 2.3 Each page a sub-step (`SourcePageTrace`); `sourcePageLog` removed
- [x] 2.4 PHPUnit: `SourcePaginateNodeTest` (sub-steps, failing middle page, page limit, cursor loop) and the three paging styles through the step in `SynchronizationFetchSourcePageTest`
- [x] 2.5 Test stubs for OpenRegister's `FlowSubStep`, `FlowSubStepLog`, `FlowPageCursor` and the step report's sub-step methods
