## ADDED Requirements

### Requirement: A contract records the last error and a field merge base (REQ-FSS-005)

A synchronization contract MUST carry `lastError`, `lastErrorAt`, `note` and `fieldHashes`. A failed write MUST set `lastError` and keep the contract without recording a hash. The next successful write MUST clear it. contract-match MUST NOT skip a contract that carries a `lastError`. The query variable `{{ retryOriginIds }}` MUST list the origin ids whose contract carries an error, at most 200 by default.

#### Scenario: A failed issue is retried on the next poll
@e2e exclude covered by PHPUnit; the Newman sync collection follows in the configuration package
- **GIVEN** a poll in which the write of issue 10042 failed
- **WHEN** the next poll renders its query
- **THEN** `retryOriginIds` contains `10042`, and after a successful write the contract's `lastError` is empty

#### Scenario: The identifier was kept
@e2e exclude covered by PHPUnit
- **GIVEN** an item whose write step reports that the target kept its own identifier
- **WHEN** contract-commit runs with `notePosition` pointing at that report
- **THEN** the contract's `note` holds it
