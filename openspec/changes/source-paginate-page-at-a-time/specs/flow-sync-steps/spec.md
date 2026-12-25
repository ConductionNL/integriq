## ADDED Requirements

### Requirement: A synchronization reads one page from a cursor (REQ-SPP-001)

`SynchronizationServiceInterface::fetchSourcePage()` MUST read one page of a synchronization's API source: the first page for a null cursor, else the page the cursor names. It MUST answer the page's objects, its page number and endpoint, `failed` and the status of a failed page, `complete` and `failureReason`, and `next`: the cursor of the following page, or null when this page was the last, was empty or failed. The cursor MUST be plain JSON and MUST NOT carry the request's headers or configured query. It MUST work for page number and offset paging, `next` links, body tokens and `Link` headers, MUST stop at a `rel="last"` count without a request past it, and MUST read every page of an incremental read with the watermark of its first page. A JSONL batch, a source without pagination and a mocked source MUST be read whole, as one page.

#### Scenario: Body-token pages one call at a time
@e2e exclude covered by PHPUnit with synthetic pages; asserted by phpunit:Service\SynchronizationFetchSourcePageTest::testBodyTokenPagesByTheTokenInTheCursor
- **GIVEN** three pages, the first two naming the next token, the third flagged last
- **WHEN** each page is read from the cursor the previous one answered
- **THEN** three requests are made, the second and third carrying the token, and the third answers no next page

#### Scenario: A failing middle page
@e2e exclude covered by PHPUnit with synthetic pages; asserted by phpunit:Service\SynchronizationFetchSourcePageTest::testAFailingMiddlePageIsFailedAndEndsTheRead
- **GIVEN** a source whose second page answers 502
- **WHEN** the second page is read
- **THEN** it answers `failed: true`, status 502, `complete: false`, `page_fetch_failed` and no next page

### Requirement: source-paginate reads one page per pass of a cursor loop (REQ-SPP-002)

Inside a repeat step that pages by cursor, source-paginate MUST read exactly one page per pass, from the loop's cursor, and MUST tell the loop the next page's cursor or that the page was the last. With more than one input item it MUST read the items one after the other: the loop's cursor names the item and its page, and after an item's last page the next pass reads the next item from its first page. Its items MUST say the read is complete only on the last page. A failed page MUST end the loop and fail the step under its `onError` policy.

#### Scenario: Every paging style, one page per pass
@e2e exclude covered by PHPUnit with synthetic pages; asserted by phpunit:Service\SynchronizationFetchSourcePageTest::testInACursorLoopTheStepReadsOnePagePerPass
- **GIVEN** a source paging by page number, by body token or by `Link` header
- **WHEN** the step runs once per pass of a cursor loop
- **THEN** each pass makes one request, the loop ends after the last page, and the last pass says the read is complete

#### Scenario: Several repositories, one after the other
@e2e exclude covered by PHPUnit with synthetic pages; asserted by phpunit:Flow\SourcePaginateNodeTest::testInACursorLoopTheItemsAreReadOneAfterTheOther
- **GIVEN** three repositories as input items, the first with two pages
- **WHEN** the step runs once per pass of a cursor loop
- **THEN** it reads the first repository's two pages, then the second's and the third's, each under its own cursor key, and each repository's last page completes that repository's read

### Requirement: Every source page is a sub-step of its step (REQ-SPP-003)

source-paginate MUST record each page it reads as a sub-step of its step, named "Source page n", with the page number and endpoint as input, the object count, whether a next page exists, its duration, and, for a failed page, the status in its error. A page read that throws MUST be recorded as failed. Without sub-step support in OpenRegister the read MUST go on and record nothing.

#### Scenario: Two pages, two sub-steps
@e2e exclude covered by PHPUnit; asserted by phpunit:Flow\SourcePaginateNodeTest::testEverySourcePageIsASubStep
- **GIVEN** a source of two pages
- **WHEN** the step reads it
- **THEN** its report carries "Source page 1" and "Source page 2", each with its endpoint and object count

### Requirement: source-paginate reads one page at a time (REQ-SPP-004)

Standing alone, source-paginate MUST read page after page through the page seam until there is no next page, a page fails, or `sourceConfig.maxPages` pages were read. A failed page MUST end the read, keep the pages before it and mark every item `complete: false` with `page_fetch_failed` and the status. A next page past the limit MUST mark the read `max_pages_reached`.

#### Scenario: A failing middle page ends the read incomplete
@e2e exclude covered by PHPUnit; asserted by phpunit:Flow\SourcePaginateNodeTest::testAFailingMiddlePageEndsTheReadIncomplete
- **GIVEN** a source whose second of three pages fails
- **WHEN** the step reads it
- **THEN** the third page is not read, the first page's objects are emitted, and every item says the read is incomplete

#### Scenario: The page limit
@e2e exclude covered by PHPUnit; asserted by phpunit:Flow\SourcePaginateNodeTest::testTheSourcePageLimitMakesTheReadIncomplete
- **GIVEN** a source with three pages and `maxPages: 2`
- **WHEN** the step reads it
- **THEN** two pages are read and the read is `max_pages_reached`
