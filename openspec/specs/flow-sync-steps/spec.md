# flow-sync-steps Specification

## Purpose
The flow steps a source synchronisation is built from: calling a source page by page, mapping its records and committing them, with the cursor and refusals each step keeps.

## Requirements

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

### Requirement: Mappings derive deterministic ids under a chosen namespace (REQ-FSS-001)

The Twig function `uuidFor(name, namespace)` MUST return the RFC 4122 UUIDv5 of `name` under `namespace`, where `namespace` is a uuid or one of `url`, `dns`, and defaults to integriq's own namespace. The same name and namespace MUST give the same uuid on every run and install. A namespace that is neither MUST be refused.

#### Scenario: The importer's ids are reproduced
@e2e exclude pure function; covered by PHPUnit against Python's uuid5 vectors and the JiraIds vectors
- **GIVEN** the name `jira:case:10042` and the namespace `url`
- **WHEN** a mapping renders `{{ uuidFor('jira:case:' ~ id, 'url') }}`
- **THEN** the result equals the uuid the Python importer computed for the same name

#### Scenario: Without a namespace the id is unchanged
@e2e exclude pure function; covered by `tests/Unit/Twig/MappingRuntimeUuidForTest.php::testANamespaceGivesTheRfcUuid` (phpunit, the `empty` and `null` cases)
- **GIVEN** a mapping that already writes `{{ uuidFor('course-marketplace:go1:course:' ~ id) }}`
- **WHEN** it runs after this change
- **THEN** it gives the same uuid as before

### Requirement: Mappings convert between document formats (REQ-FSS-002)

The Twig function `convertFormat(value, from, to)` MUST convert a value between named document formats. It MUST support `adf` to `markdown` and `adf` to `text`. An unknown pair MUST fail the mapping with an error naming the pair. A scalar input MUST pass through as text. The same format on both sides MUST return the value as it is. Another format MUST be able to join by registering a converter.

#### Scenario: A rich description becomes markdown
@e2e exclude pure function; covered by the converter fixtures
- **GIVEN** an ADF document with a heading, a nested list, a code block and a link
- **WHEN** `convertFormat(doc, 'adf', 'markdown')` runs
- **THEN** the markdown equals the fixture's expected output

#### Scenario: An unknown pair names itself
@e2e exclude pure function
- **WHEN** `convertFormat(value, 'markdown', 'adf')` runs
- **THEN** the mapping fails with an error naming `markdown` to `adf`

### Requirement: Mappings split text and quantities (REQ-FSS-003)

integriq MUST offer the Twig functions `textChunks(text, size, labelFormat)` (chunks break at the last newline or space past half the size, labelled `({n}/{N})`; a text that fits in one chunk comes back unlabelled), `splitQuantity(total, cap, decimals, minimum)` (ceil(total/cap) parts, the rounding remainder spread over the earliest parts, no part below the minimum), `sortBy(list, path, type, direction)` (stable; `type` `value`, `number` or `date`) and `dedupeConsecutive(list, path)`.

#### Scenario: A long comment becomes labelled parts
@e2e exclude pure function
- **GIVEN** a 2,500 character text and size 990
- **WHEN** `textChunks` runs
- **THEN** it returns 3 parts labelled `(1/3)`, `(2/3)`, `(3/3)` and no part exceeds 990 characters plus its label

#### Scenario: A worklog over the cap is split
@e2e exclude pure function; covered by `tests/Unit/Twig/MappingTransformRuntimeTest.php::testAQuantitySplits` (phpunit, the `remainder to the first` case)
- **GIVEN** 50 hours and a cap of 24
- **WHEN** `splitQuantity(50, 24, 2)` runs
- **THEN** it returns 16.67, 16.67 and 16.66

#### Scenario: A status history keeps changes only
@e2e exclude pure function
- **GIVEN** status entries new, new, open, new
- **WHEN** `dedupeConsecutive(entries, 'status')` runs
- **THEN** it returns the entries new, open, new

### Requirement: A content-scrub step redacts or blocks secrets and personal data (REQ-FSS-004)

The flow node `integriq.content-scrub` MUST run the OutboundContentGuard detectors over the configured fields of each item. Its configuration MUST be able to name the detectors to run, the finding types that count, the types whose value is redacted wherever it occurs once found, and the person-context words for personal dates. In mode `redact` it MUST replace each finding with `[REDACTED:{type}]` and record `_scrub.findings` per type. In mode `block` it MUST leave the fields untouched and mark the item `_scrub.blocked = true` with the redacted proposal. In mode `report` it MUST leave the fields untouched and only record the findings. The step output MUST count findings per type.

#### Scenario: A password in a ticket description is redacted
@e2e exclude node behaviour; covered by PHPUnit
- **GIVEN** an item whose `description` contains `wachtwoord: Zomer2026!`
- **WHEN** the step runs in mode `redact`
- **THEN** the description holds `[REDACTED:password]` and the step counts one `password` finding

#### Scenario: The private-mode scrub is configuration
@e2e exclude node behaviour; covered by the PHPUnit parity test
- **GIVEN** the step configured with the key material, secret and personal data detectors, the private-mode finding types, BSN and birthdate redacted at every occurrence, and the private-mode person-context words
- **WHEN** it runs over every text of the Scrub fixtures
- **THEN** the redacted text and the counts per type equal those of the private-mode scrub

### Requirement: A three-way field merge decides which side wins (REQ-FSS-006)

The node `integriq.contract-merge` MUST compare each configured field of the source value and the target value against the contract's `fieldHashes`. When one side changed, that side MUST win. When both changed to different values, the later timestamp MUST win and the conflict MUST be written to the audit trail. When neither changed, or both changed to the same value, the item MUST be marked unchanged and not written. The result MUST carry the new hash per field for the contract.

#### Scenario: Both sides changed the title
@e2e exclude node behaviour; covered by PHPUnit
- **GIVEN** a case title changed at 10:00 and the issue title changed at 10:05 since the last sync
- **WHEN** the merge runs
- **THEN** the issue title wins and an audit entry `sync.conflict` names both values

#### Scenario: An echo is skipped
@e2e exclude node behaviour; covered by `tests/Unit/Flow/ContractMergeNodeTest.php::testEchoAndUntouchedAreUnchanged` (phpunit)
- **GIVEN** both sides hold the value this sync wrote to the other
- **WHEN** the merge runs
- **THEN** the item is unchanged and nothing is audited

### Requirement: Mapping functions land as structured values (REQ-FSS-007)

A mapping rule that is a single call to one of integriq's mapping functions SHALL put the function's value in the mapped object with its native type, through OpenRegister's engine. A rule that returns a list SHALL NOT need `|json_encode` plus a `jsonToArray` cast. integriq's functions SHALL be registered under the owner `integriq`.

#### Scenario: A split lands as a list
- @e2e exclude covered by `tests/Unit/Twig/MappingStructuredResultsTest.php::testASplitLandsAsAList` (phpunit)
- **WHEN** a mapping rule is `{{ textChunks(body, 9) }}` over a body of three words
- **THEN** the mapped object holds the list of chunks, not a JSON string.
- @e2e exclude covered by `tests/Unit/Twig/MappingTransformRuntimeTest.php::testAListResultLandsAsAList` (phpunit); the chunks land as a list, not a JSON string

#### Scenario: A quantity split lands as numbers
- @e2e exclude covered by `tests/Unit/Twig/MappingStructuredResultsTest.php::testAQuantitySplitLandsAsNumbers` (phpunit)
- **WHEN** a mapping rule is `{{ splitQuantity(hours, 24) }}` with `hours: 50`
- **THEN** the mapped object holds `[16.67, 16.67, 16.66]` as numbers.
- @e2e exclude covered by `tests/Unit/Twig/MappingTransformRuntimeTest.php::testAListResultLandsAsAList` (phpunit); [16.67, 16.67, 16.66] as numbers

#### Scenario: A filtered result is asked for explicitly
- @e2e exclude covered by `tests/Unit/Twig/MappingStructuredResultsTest.php::testAFilteredResultIsAskedForExplicitly` (phpunit)
- **WHEN** a mapping rule is `{{ structured(sortBy(items, "n", "number")|column("n")) }}`
- **THEN** the mapped object holds the sorted list of numbers.
- @e2e exclude covered by `tests/Unit/Twig/MappingTransformRuntimeTest.php::testAListResultLandsAsAList` (phpunit); structured() keeps the sorted numbers as a list

### Requirement: A flow advances the incremental cursor only after a successful run (REQ-FNG-001)

A `source-paginate` read of a synchronization with `syncMode: incremental`, made inside a flow run that is not a dry run, MUST propose for that run the highest `sourceConfig.cursorField` value it read. The cursor MUST NOT move before the run ends. When the run ends completed, every proposal of a read that reached its last page and had no failed page MUST be applied; any other end MUST drop the proposals. A failed or incomplete read MUST hold its cursor for the rest of the run. A contract match that leaves an item with an origin id out of the write MUST hold every cursor of its synchronization for that run, so the next run reads the item again; an item without an origin id holds nothing, because it can never be read back. A watermark MUST NOT move back. A dry run MUST NOT propose or hold.

#### Scenario: A completed run advances the cursor
@e2e exclude covered by PHPUnit with synthetic records; asserted by phpunit:Service\Synchronization\IncrementalCursorLedgerTest::testACompletedRunAdvancesTheCursor
- **GIVEN** an incremental synchronization whose cursor is 1 December
- **WHEN** a run reads records updated up to 5 December and completes
- **THEN** the cursor is 5 December

#### Scenario: A failed run leaves the cursor
@e2e exclude covered by PHPUnit; asserted by phpunit:Service\Synchronization\IncrementalCursorLedgerTest::testAFailedRunLeavesTheCursor
- **GIVEN** a run that read records up to 5 December
- **WHEN** the run fails
- **THEN** the cursor stays at 1 December

#### Scenario: An incomplete read holds the cursor
@e2e exclude covered by PHPUnit; asserted by phpunit:Flow\SourcePaginateNodeTest::testAnIncompleteReadHoldsTheCursor
- **GIVEN** a read whose second page answers 502
- **WHEN** the run completes
- **THEN** the cursor does not move

#### Scenario: A dry run never moves the cursor
@e2e exclude covered by PHPUnit; asserted by phpunit:Flow\SourcePaginateNodeTest::testADryRunNeverProposesACursor
- **GIVEN** a dry run of the poll flow
- **WHEN** it reads the source
- **THEN** nothing is proposed and the cursor stays

#### Scenario: A left-out item holds the cursor
@e2e exclude covered by PHPUnit; asserted by phpunit:Flow\ContractMatchNodeTest::testALeftOutItemHoldsTheRunsCursor and phpunit:Service\Synchronization\IncrementalCursorLedgerTest::testAHeldRunNeverMovesAnyCursor
- **GIVEN** a run that read issues up to 5 December, and one issue whose contract cannot be claimed
- **WHEN** the run completes
- **THEN** every cursor of the synchronization stays where it was, and the next run reads that issue again

#### Scenario: A failed write holds the cursor
@e2e exclude covered by PHPUnit; asserted by phpunit:EventListener\FlowRunCursorListenerTest::testACompletedRunWithFailedWritesHoldsTheCursor
- **GIVEN** a run that read issues up to 5 December, and an object-write step that failed one of them (OpenRegister's `FlowRunTerminalEvent::getFailedWrites()` above zero)
- **WHEN** the run completes
- **THEN** every cursor of the synchronization stays where it was, and the next run reads that issue again

### Requirement: One synchronization reads many scopes, each with its own cursor (REQ-FNG-002)

`source-paginate` MUST accept `variables`, an object rendered against each input item, and MUST make them available to the synchronization's endpoint and query templates as `{{ variables.<name> }}`, also for a full synchronization. It MUST accept `cursorKey`, rendered per item: a non-empty key MUST read and advance its own watermark in `cursorWatermarks`, leaving `cursorWatermark` and every other key untouched.

#### Scenario: Two repositories in one step
@e2e exclude covered by PHPUnit; asserted by phpunit:Flow\SourcePaginateNodeTest::testOneSynchronizationReadsManyRepositoriesEachWithItsOwnCursor
- **GIVEN** two items naming the repositories `acme/one` and `acme/two`
- **WHEN** the step reads with `variables.repository` and `cursorKey` set to the repository
- **THEN** each repository is read with its own variables and proposes its own watermark

#### Scenario: A key reads its own watermark
@e2e exclude covered by PHPUnit; asserted by phpunit:Service\SynchronizationFetchSourcePageTest::testACursorKeyReadsItsOwnWatermark
- **GIVEN** a synchronization with a watermark for `acme/one` and none for `acme/two`
- **WHEN** each key is read
- **THEN** `acme/one` asks from its watermark and `acme/two` from `backfillFrom`

### Requirement: A dry run performs the reading steps and simulates the writing steps (REQ-FNG-003)

A step that only reads (apply-mapping, contract-match, source-paginate, source-probe) MUST declare OpenRegister's `IFlowReadOnly`, so a dry run performs it. A step that writes (source-call, contract-commit, contract-merge) MUST implement `IFlowWriteSimulation`. Every step MUST read the dry-run flag only through OpenRegister's `FlowRunMode::isDryRun()`. In a dry run, contract-match MUST NOT claim or save a contract; contract-commit MUST plan its page and commit nothing, stamping each decision `committed: false` and reporting `simulated: true`; contract-merge MUST merge and write no conflict on an audit trail; source-call MUST perform a GET or HEAD and send no other method, marking those items `_write.outcome: skipped`.

#### Scenario: A dry run claims and commits no contract
@e2e exclude covered by PHPUnit with synthetic records; asserted by phpunit:Flow\ContractTargetSecurerTest::testADryRunClaimsAndSavesNothing and phpunit:Flow\ContractCommitNodeTest::testADryRunCommitsNoContract
- **GIVEN** a dry run of a poll flow over 445 issues with no contracts yet
- **WHEN** the contract steps run
- **THEN** no contract is claimed or saved, and each step reports what it would have done

#### Scenario: A dry run reads the source and sends no write
@e2e exclude covered by PHPUnit; asserted by phpunit:Flow\SourceCallNodeTest::testADryRunPerformsAReadAndSkipsAWrite
- **GIVEN** a flow with a GET source call and a POST source call
- **WHEN** it runs as a dry run
- **THEN** the GET is sent, the POST is not, and its items are marked skipped

#### Scenario: A dry run writes no merge conflict
@e2e exclude covered by PHPUnit; asserted by phpunit:Flow\ContractMergeNodeTest::testADryRunMergesAndAuditsNothing
- **GIVEN** a field changed on both sides since the last sync
- **WHEN** contract-merge runs in a dry run
- **THEN** the merge result names the conflict, and nothing is written on the target's audit trail
