## ADDED Requirements

### Requirement: Mappings derive deterministic ids under a chosen namespace (REQ-FSS-001)

The Twig function `uuidFor(name, namespace)` MUST return the RFC 4122 UUIDv5 of `name` under `namespace`, where `namespace` is a uuid or one of `url`, `dns`, and defaults to integriq's own namespace. The same name and namespace MUST give the same uuid on every run and install.

#### Scenario: The importer's ids are reproduced
@e2e exclude pure function; covered by PHPUnit against the Python importer's vectors
- **GIVEN** the name `jira:case:10042` and the namespace `url`
- **WHEN** a mapping renders `{{ uuidFor('jira:case:' ~ issue.id, 'url') }}`
- **THEN** the result equals the uuid the Python importer computed for the same name

### Requirement: Mappings convert between document formats (REQ-FSS-002)

The Twig function `convertFormat(value, from, to)` MUST convert a value between named document formats. It MUST support `adf` to `markdown` and `adf` to `text`. An unknown pair MUST fail the mapping with an error naming the pair. A scalar input MUST pass through as text.

#### Scenario: A rich description becomes markdown
@e2e exclude pure function; covered by the converter fixtures
- **GIVEN** an ADF document with a heading, a nested list, a code block and a link
- **WHEN** `convertFormat(doc, 'adf', 'markdown')` runs
- **THEN** the markdown equals the fixture's expected output

### Requirement: Mappings split text and quantities (REQ-FSS-003)

integriq MUST offer the Twig functions `textChunks(text, size, labelFormat)` (chunks break at the last newline or space past half the size, labelled `({n}/{N})`), `splitQuantity(total, cap, decimals)` (ceil(total/cap) parts, the rounding remainder spread evenly), `sortBy(list, path)` and `dedupeConsecutive(list, path)`.

#### Scenario: A long comment becomes labelled parts
@e2e exclude pure function
- **GIVEN** a 2,500 character text and size 990
- **WHEN** `textChunks` runs
- **THEN** it returns 3 parts labelled `(1/3)`, `(2/3)`, `(3/3)` and no part exceeds 990 characters plus its label

### Requirement: A content-scrub step redacts or blocks secrets and personal data (REQ-FSS-004)

The flow node `integriq.content-scrub` MUST run the OutboundContentGuard detectors over the configured fields of each item. In mode `redact` it MUST replace each finding with `[REDACTED:{type}]` and record `_scrub.findings` per type. In mode `block` it MUST leave the fields untouched and mark the item `_scrub.blocked = true` with the redacted proposal. The step output MUST count findings per type.

#### Scenario: A password in a ticket description is redacted
@e2e exclude node behaviour; covered by PHPUnit
- **GIVEN** an item whose `description` contains `wachtwoord: Zomer2026!`
- **WHEN** the step runs in mode `redact`
- **THEN** the description holds `[REDACTED:password]` and the step counts one `password` finding

### Requirement: A contract records the last error and a field merge base (REQ-FSS-005)

A synchronization contract MUST carry `lastError`, `lastErrorAt`, `note` and `fieldHashes`. A failed write MUST set `lastError` and keep the contract. The next successful write MUST clear it. The query variable `{{ retryOriginIds }}` MUST list the origin ids whose contract carries an error, at most 200.

#### Scenario: A failed issue is retried on the next poll
@e2e exclude covered by the Newman sync collection
- **GIVEN** a poll in which the write of issue 10042 failed
- **WHEN** the next poll renders its query
- **THEN** `retryOriginIds` contains `10042`, and after a successful write the contract's `lastError` is empty

### Requirement: A three-way field merge decides which side wins (REQ-FSS-006)

The node `integriq.contract-merge` MUST compare each configured field of the source value and the target value against the contract's `fieldHashes`. When one side changed, that side MUST win. When both changed to different values, the later timestamp MUST win and the conflict MUST be written to the audit trail. When neither changed, the item MUST be marked unchanged and not written.

#### Scenario: Both sides changed the title
@e2e exclude covered by the GitHub Newman collection
- **GIVEN** a case title changed at 10:00 and the issue title changed at 10:05 since the last sync
- **WHEN** the merge runs
- **THEN** the issue title wins and an audit entry `sync.conflict` names both values

### Requirement: A source call retries a transient provider error (REQ-FSS-007)

A source-call step MUST call again, after a pause, when the answer is a transient provider error: a status in the effective retry policy's `retryableStatusCodes` (default 429, 502, 503 and 504). The effective policy is the called Source's `retryPolicy`, overridden per key by the step's own `retryPolicy`; without either, a call is made once, as before. The pause is the policy's backoff (`fixed` or capped `exponential`) or the answer's `Retry-After`, whichever is longer, and never more than `maxDelayMs`. A call is made at most `maxAttempts` times in all. The same retry applies to every page a paginated step reads. A non-transient error (such as a 404) is never retried. A package's optional read (such as Jira watchers) uses `onError: continue`, so one read that keeps failing never stops the item or the backfill. Its failure is recorded as the item's contract `lastError` by a contract-commit step after the read, so the next run reads the item again.

#### Scenario: A 503 followed by a 200 is retried
- @e2e exclude covered by `tests/Unit/Flow/SourceCallNodeTest.php::testATransientErrorIsRetriedUntilItSucceeds` (phpunit)

- GIVEN a Source with `retryPolicy.maxAttempts` 3
- WHEN a source-call step's call answers 503 and the next call answers 200
- THEN the item carries the 200 answer and no error
- @e2e exclude covered by `tests/Unit/Flow/SourceCallRetryTest.php::testA503ThenA200IsRetriedOnce` (phpunit); one retry after the backoff, the 200 answer is the result

#### Scenario: A persistent error on an optional read lets the item through
- @e2e exclude covered by `tests/Unit/Flow/SourceCallNodeTest.php::testAPersistentTransientErrorStopsAtMaxAttempts` (phpunit)

- GIVEN a source-call step with `onError: continue` and a Source with `retryPolicy.maxAttempts` 3
- WHEN every call answers 503
- THEN the call is made 3 times and the item continues, carrying the error
- @e2e exclude covered by `tests/Unit/Flow/SourceCallRetryTest.php::testAPersistentErrorStopsAtMaxAttemptsWithExponentialBackoff` and `tests/Unit/Flow/SourceCallRetryTest.php::testTheJiraTempoPackageRetriesAndKeepsGoingOnAnOptionalRead` (phpunit)

#### Scenario: A failed optional read is recorded on the contract
- @e2e exclude covered by `tests/Unit/Flow/ContractCommitNodeTest.php::testAFailedOptionalReadAfterTheCommitIsRecordedOnTheContract` (phpunit)

- GIVEN the Jira package's issue children, whose watchers read continues on error
- WHEN the watchers read of an issue still fails after its retries
- THEN the issue's contract, committed by the upsert, gets the read's error as `lastError` and keeps its target
- AND the next run does not skip the issue as unchanged
- @e2e exclude covered by `tests/Unit/Flow/ContractCommitNodeTest.php::testAFailedOptionalReadAfterTheCommitIsRecordedOnTheContract` (phpunit)
