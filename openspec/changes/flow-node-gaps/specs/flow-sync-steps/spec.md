## ADDED Requirements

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
