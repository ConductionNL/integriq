# oso-adapter Specification

## Purpose
Integriq gains an OSO (Overstapservice Onderwijs, Kennisnet) provider seam,
both directions, so learniq's `oso` DataExchangeJob can export an
overstapdossier (already gated by learniq's own `OsoDossierReviewGuard`
parent-review lifecycle, enforced before the job leaves `queued` per
`DataExchangeRunGuard::GATED_TARGETS`) and receive an inbound
overstapdossier from another school, without embedding an OSO client of
its own. Per D3 (`decisions.md`) and ADR-022, integrations live in
integriq; learniq keeps the job type, export lifecycle gate, and (via the
sibling `oso-inbound-contract` change) the `OsoImportDossier` schema and
its own review lifecycle for imports. OSO is one of the four
certificate/aansluiting-gated families named in M3(c) — the adapter ships
now, live traffic waits on Kennisnet's OSO aansluiting approval.

## Requirements

### Requirement: REQ-001: OSO export provider abstraction with log and Kennisnet bindings

Integriq MUST define an `OsoProviderInterface`
(`lib/Service/Oso/OsoProviderInterface.php`) with `getProviderId()`,
`getConfigSchema()`, and `sendExport(sourceConfiguration, kenmerk,
payload)`. A source's `configuration.provider` (`log`|`kennisnet`) selects
the binding at runtime, mirroring `RodProviderInterface`. `log` MUST
remain usable with no configuration and MUST be the default. `kennisnet`
(`OsoKennisnetClient`) MUST resolve its signing certificate by reference
through `PkiOverheidCredentialResolver` and MUST refuse closed, naming
what is missing, when no `certificateRef` resolves.

#### Scenario: the log provider sends nothing over the network and returns a synthetic ref
- GIVEN a source with `configuration.provider: log` (or absent)
- WHEN `sendExport()` is called with a complete export payload
- THEN a synthetic `MOCK-OSO-<n>` ref SHALL be returned with no outbound HTTP call
- @e2e exclude covered by `tests/Unit/Service/Oso/LogOsoProviderTest.php::testSendExportReturnsSyntheticRef` (phpunit); backend behaviour with no browser surface

#### Scenario: the Kennisnet provider refuses closed without a certificate reference
- GIVEN a source with `configuration.provider: kennisnet` and no `certificateRef`
- WHEN `sendExport()` is called
- THEN `OsoProviderException` SHALL be raised naming the missing certificate reference, and no envelope SHALL be built
- @e2e exclude covered by `tests/Unit/Service/Oso/OsoKennisnetClientTest.php::testSendExportRefusesClosedWhenSigningMaterialUnresolvable` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-002: Export envelope translation with a literal-leak guard

The system MUST translate an export payload (`learnerEckId`,
`targetSchoolBrin`, `categories[]`, `attachmentRefs[]`) into an OSO
envelope via `OsoExportEnvelopeTranslator::translate()`. Any missing/empty
required field MUST raise `OsoTranslationException` naming the field
BEFORE any envelope is built. This translator MUST NOT re-check
pending-parent-review — a dispatched job already cleared
`DataExchangeRunGuard`.

#### Scenario: a complete export payload translates to a valid envelope
- GIVEN a payload with `learnerEckId`, `targetSchoolBrin`, and at least one `categories` entry
- WHEN `translate()` is called
- THEN an envelope SHALL be returned carrying the learner id, target school, and every category
- @e2e exclude covered by `tests/Unit/Service/Oso/OsoExportEnvelopeTranslatorTest.php::testCompletePayloadTranslatesToValidEnvelope` (phpunit); backend behaviour with no browser surface

#### Scenario: a missing required field never reaches the envelope
- GIVEN a payload missing `targetSchoolBrin`
- WHEN `translate()` is called
- THEN `OsoTranslationException` SHALL be raised naming `targetSchoolBrin`, and no envelope SHALL be returned or sent
- @e2e exclude covered by `tests/Unit/Service/Oso/OsoExportEnvelopeTranslatorTest.php::testMissingRequiredFieldNeverReachesEnvelope` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-003: Import parsing into learniq's OsoImportDossier field shape

The system MUST parse an inbound OSO XML overstapdossier via
`OsoImportTranslator::translate()` into
`{sourceSchoolBrin, learnerEckId, categories, draftProfile, attachmentRefs}`
— the field names `oso-inbound-contract`'s `OsoImportDossier` expects — and
dispatch `OsoDossierReceivedEvent` (ADR-041) carrying them, for learniq's
own listener to materialise. Integriq MUST NEVER write learniq's
`OsoImportDossier` object directly. Parsing MUST be XXE-hardened via the
shared `StufXmlParser`.

#### Scenario: a complete inbound dossier dispatches OsoDossierReceivedEvent
- GIVEN a well-formed OSO XML overstapdossier naming a sending school BRIN and a learner ECK iD
- WHEN `POST /api/oso/import` is received and verified
- THEN `OsoDossierReceivedEvent` SHALL be dispatched carrying `sourceSchoolBrin` and `learnerEckId`
- @e2e exclude covered by `tests/Unit/Service/OsoServiceTest.php::testReceiveImportPersistsAndDispatches` (phpunit); backend behaviour with no browser surface

#### Scenario: a malformed inbound dossier is logged and never dispatched
- GIVEN a malformed or empty XML body
- WHEN `POST /api/oso/import` is received and verified
- THEN no `OsoDossierReceivedEvent` SHALL be dispatched and the failure SHALL be logged, never a 500
- @e2e exclude covered by `tests/Unit/Service/OsoServiceCoverageTest.php::testReceiveImportDropsUnparseableDossier` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-004: Push export, signed inbound import, and signed export retour

`POST /api/oso/export` MUST let an authenticated NC session register an
export, returning `{ref, direction, status}` on success, HTTP 400 on a
missing required field, HTTP 503 `not_configured` when no active
`type=oso` source exists. `POST /api/oso/import` and `POST /api/oso/retour`
MUST verify the inbound request's HMAC signature via
`WebhookSignatureService` BEFORE any processing; an unsigned or tampered
request MUST return HTTP 401 with no state change. A verified request to
either endpoint MUST always acknowledge `{received: true}`, even when
translation fails internally.

#### Scenario: a valid export request returns a ref and status
- GIVEN an authenticated session and a configured `log` OSO source
- WHEN `POST /api/oso/export` is called with a complete export payload
- THEN HTTP 200 SHALL be returned with `{ref, direction: "export", status: "sent"}`
- @e2e exclude covered by `tests/Unit/Controller/OsoControllerTest.php::testExportReturnsResult` (phpunit); backend behaviour with no browser surface

#### Scenario: an unsigned import request is rejected before any processing
- GIVEN a `POST /api/oso/import` request with a missing or invalid signature header
- WHEN received
- THEN HTTP 401 SHALL be returned and no `oso_message` record SHALL be created
- @e2e exclude covered by `tests/Unit/Controller/SignedWebhookReceiptGoldenTest.php::testAnUnverifiedDeliveryIsTheGatesAnswer` (phpunit); data set 'oso import': the signature gate's 401 is the answer and receiveImport() is never called

#### Scenario: a verified import request always acknowledges receipt
- GIVEN a correctly signed but unparseable import body
- WHEN received
- THEN the endpoint SHALL still respond `{received: true}` and log the parse failure
- @e2e exclude covered by `tests/Unit/Service/OsoServiceCoverageTest.php::testReceiveImportDropsUnparseableDossier` (phpunit) and `tests/Unit/Controller/SignedWebhookReceiptGoldenTest.php::testAVerifiedDeliveryIsStored` (phpunit, data set `oso import`); an unparseable body is logged and dropped without an exception, and a verified delivery whose service call returns answers 200 `{received: true}`

### Requirement: REQ-005: Per-message audit persistence and isolated retry

Every export attempt and every inbound import/retour MUST persist one
`oso_message` OR record (`direction` — `export`|`import`, `status`, `ref`,
`kenmerk`, `error`, `syncedAt`). `OsoRetryJob` (hourly `TimedJob`,
`allowParallelRuns=false`) MUST re-attempt every `oso_message` row with
`status: failed` or `pending` and `direction: export`, with per-message
isolation.

#### Scenario: a successful export persists a sent record with its ref
- GIVEN a complete export payload pushed against the `log` provider
- WHEN `OsoService::sendExport()` completes
- THEN an `oso_message` record SHALL be persisted with `direction: export`, `status: sent`, and the provider-returned `ref`
- @e2e exclude covered by `tests/Unit/Service/OsoServiceTest.php::testSuccessfulExportPersistsSentRecord` (phpunit); backend behaviour with no browser surface

#### Scenario: one failing retry does not abort the sweep
- GIVEN two failed export `oso_message` rows, one of which raises on retry
- WHEN `retryFailed()` runs
- THEN the failing row SHALL be logged and skipped while the other row is still retried
- @e2e exclude covered by `tests/Unit/Service/OsoServiceTest.php::testOneFailingRetryDoesNotAbortTheSweep` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-006: Data minimisation is a pass-through, not a integriq decision

The system MUST transmit exactly the `categories` array learniq's payload
supplies, marking `included: false` entries as excluded rather than
omitting or reinterpreting them. Integriq MUST NOT decide which categories
are sent — that decision is learniq's (data-minimisation, parent inzage),
per `M3-integrations.md` row I3.

#### Scenario: an excluded category is transmitted as excluded, not omitted
- GIVEN an export payload with a category marked `included: false`
- WHEN the envelope is built
- THEN the envelope SHALL still reference that category with its excluded state, never silently drop it
- @e2e exclude covered by `tests/Unit/Service/Oso/OsoExportEnvelopeTranslatorTest.php::testExcludedCategoryTransmittedNotOmitted` (phpunit); backend behaviour with no browser surface

### Requirement: The import and the retour act as the OSO connection's account (REQ-020)

`POST /api/oso/import and POST /api/oso/retour` MUST authenticate a delivery against the `oso-webhook` consumer, as REQ-CM-020 of `consumer-management` describes, and MUST run every OpenRegister write as that consumer's account. A bad signature MUST answer 401. A missing connection, account or right MUST answer 503 and write nothing. A write OpenRegister refuses MUST answer 503, never 200. Ruben approved this model on 2026-10-04.

#### Scenario: A signed delivery without a session is stored as the connection's account

- GIVEN a `oso-webhook` consumer whose account may write `oso_message`
- WHEN the OSO platform posts a correctly signed delivery without a session
- THEN it is stored
- AND every write runs as that account
- @e2e exclude covered by `tests/Unit/Controller/XmlWebhooksConsumerTest.php::testASignedDeliveryIsStoredAsTheConnectionsAccount` (phpunit); backend behaviour with no browser surface

#### Scenario: A connection without a usable account answers 503

- GIVEN a `oso-webhook` consumer without an account
- WHEN a correctly signed delivery arrives
- THEN the answer is 503 and nothing is written
- @e2e exclude covered by `tests/Unit/Controller/XmlWebhooksConsumerTest.php::testAConnectionWithoutAnAccountAnswers503` (phpunit); backend behaviour with no browser surface

#### Scenario: A wrong signature answers 401

- GIVEN a `oso-webhook` consumer
- WHEN a delivery arrives signed with another secret
- THEN the answer is 401 and nothing is written
- @e2e exclude covered by `tests/Unit/Controller/XmlWebhooksConsumerTest.php::testAWrongSignatureAnswers401` (phpunit); backend behaviour with no browser surface
