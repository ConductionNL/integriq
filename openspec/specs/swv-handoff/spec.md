# swv-handoff Specification

## Purpose
Provide the integriq-side wire adapter for the SWV (samenwerkingsverband) support-request/TLV hand-off to Kindkans-shaped and LDOS-shaped receivers, per the abstract integration pattern (learniq declares the `swv` job type and composes the dossier; integriq owns the adapter — D3, decisions.md). M3-integrations.md row I10.

## Requirements

### Requirement: Dormant SWV hand-off client with deterministic mock default (REQ-001)
The system MUST provide an abstract `SwvHandoffClient` with exactly one concrete subclass active by default, `SwvHandoffClientMock`, returning a deterministic, canned acknowledgement and never performing network I/O. Each client MUST expose `flavour()` returning `mock` (or, for a future live binding, `https`).

#### Scenario: Mock client returns a deterministic acknowledgement
- GIVEN a `SwvHandoffClientMock` instance
- WHEN `handOff('swv-kindkans', $dossier)` is called with any dossier array
- THEN it returns an array with `referenceId`, `acceptedStatus` and `receivedAt` keys
- AND `flavour()` returns `mock`
- @e2e exclude covered by `tests/Unit/Adapters/Swv/SwvHandoffClientMockTest.php::testHandOffReturnsDeterministicAcknowledgementShape` (phpunit); the mock answers referenceId, acceptedStatus and receivedAt and reports flavour mock

### Requirement: Source adapter maps an already-composed dossier onto the receiver's envelope (REQ-002)
The system MUST provide a `SwvHandoffSourceAdapter` that calls the configured `SwvHandoffClient`, maps the already-composed SWV dossier (support-request and TLV fields) onto the receiver-shaped envelope, and logs a non-PII-bearing summary. Pupil-identifying values (`pupilReference`, any BSN-shaped value) MUST NEVER be passed to the logger.

#### Scenario: Source adapter hands off a dossier and returns the acknowledgement
- GIVEN the `SwvHandoffSourceAdapter` is configured with the mock client
- WHEN `handOffDossier('swv-kindkans', $dossier)` is called with a dossier containing `pupilReference`, `requestType`, `tlvRequested`
- THEN the returned acknowledgement carries a `referenceId`
- AND the debug log entry contains no `pupilReference` value
- @e2e exclude covered by `tests/Unit/Sources/Swv/SwvHandoffSourceAdapterTest.php::testHandOffDossierLogsNoPupilIdentifyingValue` (phpunit); the acknowledgement carries a referenceId and the debug context holds no pupilReference value

### Requirement: Two dormant Source rows, one per receiver, sharing one adapter class (REQ-003)
The system MUST seed two Source rows in `lib/sources.seed.json` — `swv-kindkans`, `swv-ldos` — each `isEnabled: false`, each referencing `SwvHandoffSourceAdapter` as `adapterClass`, each gated behind `swv.handoff.feature_flag`.

#### Scenario: Both receiver rows are seeded and dormant
- GIVEN `lib/sources.seed.json` after this change
- WHEN the sources list is parsed
- THEN it contains exactly two new rows with ids `swv-kindkans`, `swv-ldos`
- AND each has `isEnabled: false`
- @e2e exclude covered by `tests/Unit/Sources/Swv/SwvSourceSeedTest.php::testBothReceiverRowsAreSeededAndDormant` (phpunit); the seed holds exactly swv-kindkans and swv-ldos, both isEnabled false, on one adapter class

### Requirement: The Privacyconvenant holder question is recorded, never enforced (REQ-004)
The system MUST expose a `privacyconvenantHolder()` method reading the `swv.privacyconvenant.holder` app-config key (default empty string) and include its value in the debug-log summary. This value MUST NOT gate `isActive()` or any dispatch logic — it is an operational record, not a code blocker.

#### Scenario: An unset Privacyconvenant holder does not block a mock hand-off
- GIVEN `swv.privacyconvenant.holder` is unset (empty string)
- WHEN `handOffDossier()` is called with the mock client
- THEN the call succeeds and returns an acknowledgement
- AND the debug log records `privacyconvenantHolder: ''`
- @e2e exclude covered by `tests/Unit/Sources/Swv/SwvHandoffSourceAdapterTest.php::testHandOffSucceedsWithNoPrivacyconvenantHolderRecorded` (phpunit); an empty holder still returns an acknowledgement and the debug line records privacyconvenantHolder ''

### Requirement: A live client hands a support request to the SWV system (REQ-005)

Integriq MUST ship a live `SwvHandoffClient` and bind it when the receiver source's live flag is on. The client MUST send the composed dossier to the receiver's address with a brokered credential and MUST record the receiver's acknowledgement. With the flag off, the mock MUST stay bound.

#### Scenario: a dossier reaches the samenwerkingsverband
- GIVEN a receiver source with the live flag on
- WHEN a school hands over a support request
- THEN the receiver acknowledges it and the acknowledgement is recorded

#### Scenario: a failed hand-off is kept
- GIVEN the receiver is unreachable
- WHEN the hand-off runs
- THEN the dossier stays queued and the failure is recorded
- @e2e exclude covered by `tests/Unit/Adapters/Swv/SwvHandoffClientHttpTest.php::testAnUnreachableReceiverThrows`, `tests/Unit/Service/Exchange/ExchangeTargetDispatcherTest.php::testAnUnreachableSwvReceiverKeepsTheDossierAsASendFailure` and `tests/Unit/Service/Exchange/ExchangeJobRunnerTest.php::testAPartialRunRecordsItsRejections` (phpunit); an unreachable receiver throws, the dossier is not accepted but returned as a send-failed rejection while the job's other dossier goes through, and the runner stores each rejection for resubmission
