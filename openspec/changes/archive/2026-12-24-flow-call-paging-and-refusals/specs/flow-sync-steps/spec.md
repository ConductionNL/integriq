## ADDED Requirements

### Requirement: A source-call reads every page of its answer (REQ-FNG-003)

A `source-call` step with `paginate` MUST follow the answer's pages in the configured mode (`offset`, `page`, `bodyToken`, `linkHeader`, `nextLink`) through the same source, MUST check every next endpoint against the source location before it is sent, and MUST NOT follow a next link on another origin. It MUST join every page's entries at `resultsPath` in the first page's body and MUST say in `pagination` how many pages it read and whether the read was complete. A failed next page MUST fail the step under its `onError` policy.

#### Scenario: Offset paging
@e2e exclude covered by PHPUnit with synthetic pages; asserted by phpunit:Flow\SourceCallNodePagingTest::testOffsetPagingReadsUntilTheTotal
- **GIVEN** a comment endpoint announcing 5 comments, 2 per page
- **WHEN** the step reads with `mode: offset`
- **THEN** three requests are made and the body holds all 5 comments

#### Scenario: Body-token paging
@e2e exclude covered by PHPUnit with synthetic pages; asserted by phpunit:Flow\SourceCallNodePagingTest::testBodyTokenPagingFollowsTheToken
- **GIVEN** a worklog endpoint naming the next page's token in its answer
- **WHEN** the step reads with `mode: bodyToken`
- **THEN** each next request carries the token until no token comes back

#### Scenario: Link-header paging
@e2e exclude covered by PHPUnit with synthetic pages; asserted by phpunit:Flow\SourceCallNodePagingTest::testLinkHeaderPagingFollowsNextOnTheSameSource
- **GIVEN** an answer with a `Link` header naming the next page on the same source
- **WHEN** the step reads with `mode: linkHeader`
- **THEN** the next page is read and its entries are joined

### Requirement: A refused item reaches the contract's last error (REQ-FNG-004)

An item carrying `_rejected` MUST NOT be committed by `contract-commit`, and its contract MUST record `Rejected: <reason>` as `lastError`. `apply-mapping` MUST mark an item `_rejected` (with the reason, the mapping and the step) when the mapping answers `{"_rejected": {"reason": ...}}`, and MUST NOT place that result.

#### Scenario: A mapping refuses an issue
@e2e exclude covered by PHPUnit; asserted by phpunit:Flow\ContractCommitNodeTest::testARejectedItemRecordsItsReasonAsTheLastError
- **GIVEN** an item refused with the reason "no project key"
- **WHEN** contract-commit runs
- **THEN** its contract's `lastError` is "Rejected: no project key" and nothing is committed

### Requirement: Content scrub reaches every element of a list (REQ-FNG-005)

A `content-scrub` field path MUST accept `*` segments and MUST scrub the value at every element they reach, with no cap.

#### Scenario: 150 comments
@e2e exclude covered by PHPUnit; asserted by phpunit:Flow\ContentScrubNodeTest::testAListPathScrubsEveryElementPastAHundred
- **GIVEN** an item with 150 comments, each holding a password
- **WHEN** the step redacts `text.comments.*.body`
- **THEN** all 150 bodies are redacted
