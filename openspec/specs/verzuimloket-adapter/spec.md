# verzuimloket-adapter Specification

## Purpose
Integriq gains a DUO Verzuimloket (VSV-M2M) provider seam over Edukoppeling
transport so learniq's `leerplicht` DataExchangeJob can dispatch the
16-uur/4-weken melding (Leerplichtwet art. 21a, statutory 5-werkdagen
deadline per `recon/legal-po-2026-09-25.md`) and receive DUO's
acknowledgement back, without embedding a DUO client of its own. Per D3
(`decisions.md`) and ADR-022, integrations live in integriq; learniq keeps
the job type, dossier composition (`AttendanceFlag`/`AttendanceThreshold`)
and any lifecycle handling. Verzuimloket is one of the four
DUO-certificate-gated families named in M3(c) — the adapter ships now, live
traffic waits on the certificate.

## Requirements

### Requirement: REQ-001: Verzuimloket provider abstraction with log and Edukoppeling bindings

Integriq MUST define a `VerzuimloketProviderInterface`
(`lib/Service/Verzuimloket/VerzuimloketProviderInterface.php`) with
`getProviderId()`, `getConfigSchema()`, and
`send(sourceConfiguration, meldingType, kenmerk, payload)`. A source's
`configuration.provider` (`log`|`edukoppeling`) selects the binding at
runtime, mirroring `RodProviderInterface`. `log` MUST remain usable with no
configuration and MUST be the default when `configuration.provider` is
absent. `edukoppeling` (`VerzuimloketEdukoppelingClient`) MUST resolve its
signing certificate by reference through `PkiOverheidCredentialResolver`
and MUST refuse closed, naming what is missing, when no `certificateRef`
resolves.

#### Scenario: the log provider sends nothing over the network and returns a synthetic ref
- GIVEN a source with `configuration.provider: log` (or absent)
- WHEN `send()` is called with `meldingType: eerste-melding`
- THEN a synthetic `MOCK-VERZUIM-<n>` ref SHALL be returned with no outbound HTTP call
- @e2e exclude covered by `tests/Unit/Service/Verzuimloket/LogVerzuimloketProviderTest.php::testSendReturnsSyntheticRef` (phpunit); backend behaviour with no browser surface

#### Scenario: the Edukoppeling provider refuses closed without a certificate reference
- GIVEN a source with `configuration.provider: edukoppeling` and no `certificateRef`
- WHEN `send()` is called
- THEN `VerzuimloketProviderException` SHALL be raised naming the missing certificate reference, and no envelope SHALL be built
- @e2e exclude covered by `tests/Unit/Service/Verzuimloket/VerzuimloketEdukoppelingClientTest.php::testSendRefusesClosedWhenSigningMaterialUnresolvable` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-002: Outbound envelope translation with a literal-leak guard

The system MUST translate a `meldingType` (`eerste-melding`|
`herhaalmelding`|`langdurig-relatief-verzuim`) plus its field payload into
an Edukoppeling envelope via `VerzuimloketEnvelopeTranslator::translate()`.
Any required field for that `meldingType` that is missing, null, or empty
MUST raise `VerzuimloketTranslationException` naming the field BEFORE any
envelope is built. The envelope shape follows the same Edukoppeling/StUF
convention as `integriq-adapter-rod`'s translator, not a verified DUO
Verzuimloket berichtdefinitie (none was in the corpus) — isolated behind
this one translator.

#### Scenario: a complete eerste-melding translates to a valid envelope
- GIVEN a payload with `bsn`, `windowStart`, `windowEnd`, `metricValue` all populated
- WHEN `translate()` is called with `meldingType: eerste-melding`
- THEN an envelope SHALL be returned carrying all four fields plus any `breachingRecords`/`interventions` present
- @e2e exclude covered by `tests/Unit/Service/Verzuimloket/VerzuimloketEnvelopeTranslatorTest.php::testCompleteEersteMeldingTranslatesToValidEnvelope` (phpunit); backend behaviour with no browser surface

#### Scenario: a missing required field never reaches the envelope
- GIVEN a payload missing `metricValue` for `meldingType: eerste-melding`
- WHEN `translate()` is called
- THEN `VerzuimloketTranslationException` SHALL be raised naming `metricValue`, and no envelope SHALL be returned or sent
- @e2e exclude covered by `tests/Unit/Service/Verzuimloket/VerzuimloketEnvelopeTranslatorTest.php::testMissingRequiredFieldNeverReachesEnvelope` (phpunit); backend behaviour with no browser surface

#### Scenario: langdurig-relatief-verzuim requires no windowEnd
- GIVEN a payload with `bsn` and a `startDate` but no `windowEnd` for `meldingType: langdurig-relatief-verzuim`
- WHEN translated
- THEN the envelope SHALL be built successfully without requiring `windowEnd`
- @e2e exclude covered by `tests/Unit/Service/Verzuimloket/VerzuimloketEnvelopeTranslatorTest.php::testLrvDoesNotRequireWindowEnd` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-003: DUO acknowledgement translation to a typed event

The system MUST translate a DUO acknowledgement/retour into a
`VerzuimloketAcknowledgementReceivedEvent` (ADR-041) via
`VerzuimloketAcknowledgementTranslator::translate()`, carrying `kenmerk`,
`signaalcode`, `signaalOmschrijving`, and `accepted` (bool), mirroring
`RodAcknowledgementTranslator`. A retour with an empty or missing
`kenmerk` MUST be rejected BEFORE any event is dispatched.

#### Scenario: an accepted acknowledgement dispatches an event with accepted true
- GIVEN a DUO retour with `signaalcode: 0` and a valid `kenmerk`
- WHEN `translate()` is called
- THEN `VerzuimloketAcknowledgementReceivedEvent` SHALL be dispatched with `accepted: true`
- @e2e exclude covered by `tests/Unit/Service/Verzuimloket/VerzuimloketAcknowledgementTranslatorTest.php::testAcceptedAcknowledgementTranslatesAcceptedTrue` (phpunit); backend behaviour with no browser surface

#### Scenario: a retour with no kenmerk is rejected before any event
- GIVEN a retour with an empty `kenmerk`
- WHEN translated
- THEN `VerzuimloketTranslationException` SHALL be raised and no event SHALL be dispatched
- @e2e exclude covered by `tests/Unit/Service/Verzuimloket/VerzuimloketAcknowledgementTranslatorTest.php::testMissingKenmerkRaisesBeforeAnyUpdate` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-004: Push endpoint and signed retour receiver

`POST /api/verzuimloket/berichten` MUST let an authenticated NC session
register a verzuimloket melding, returning `{ref, meldingType, status}` on
success, HTTP 400 on a missing required field, and HTTP 503
`not_configured` when no active `type=verzuimloket` source exists or the
selected binding cannot resolve its certificate. `POST
/api/verzuimloket/retour` MUST verify the inbound request's HMAC signature
via `WebhookSignatureService` BEFORE any processing; an unsigned or
tampered request MUST return HTTP 401 with no state change. A verified
retour MUST always acknowledge `{received: true}`, even when translation
fails internally.

#### Scenario: a valid push request returns a ref and status
- GIVEN an authenticated session and a configured `log` verzuimloket source
- WHEN `POST /api/verzuimloket/berichten` is called with a complete eerste-melding payload
- THEN HTTP 200 SHALL be returned with `{ref, meldingType: "eerste-melding", status: "sent"}`
- @e2e exclude covered by `tests/Unit/Controller/VerzuimloketControllerTest.php::testBerichtenReturnsResult` (phpunit); backend behaviour with no browser surface

#### Scenario: an unsigned retour is rejected before any processing
- GIVEN a `POST /api/verzuimloket/retour` request with a missing or invalid signature header
- WHEN received
- THEN HTTP 401 SHALL be returned and no `verzuim_message` record SHALL be created
- @e2e exclude covered by `tests/Unit/Controller/SignedWebhookReceiptGoldenTest.php::testAnUnverifiedDeliveryIsTheGatesAnswer` (phpunit); data set for this receiver: the signature gate's 401 is the answer and the service that writes the message record is never called

#### Scenario: a verified retour always acknowledges receipt
- GIVEN a correctly signed retour whose `kenmerk` does not resolve to any known local message
- WHEN received
- THEN the endpoint SHALL still respond `{received: true}` and log the unresolved reference
- @e2e exclude covered by `tests/Unit/Service/VerzuimloketServiceTest.php::testAnUnresolvedKenmerkIsLoggedAndTheRetourIsStillReceived` (phpunit) and `tests/Unit/Controller/SignedWebhookReceiptGoldenTest.php::testAVerifiedDeliveryIsStored` (phpunit, data set `verzuimloket retour`); an unresolved kenmerk is logged with the kenmerk and the retour is received without an exception, and a verified delivery whose service call returns answers 200 `{received: true}`

### Requirement: REQ-005: Per-message audit persistence and isolated retry

Every outbound send attempt and every inbound retour MUST persist one
`verzuim_message` OR record (`direction`, `meldingType`, `status`, `ref`,
`kenmerk`, `signaalcode`, `error`, `syncedAt`). `VerzuimloketRetryJob`
(hourly `TimedJob`, `allowParallelRuns=false`) MUST re-attempt every
`verzuim_message` row with `status: failed` or `pending`, with
per-message isolation.

#### Scenario: a successful outbound send persists a sent record with its ref
- GIVEN a complete eerste-melding push against the `log` provider
- WHEN `VerzuimloketService::sendMelding()` completes
- THEN a `verzuim_message` record SHALL be persisted with `direction: outbound`, `status: sent`, and the provider-returned `ref`
- @e2e exclude covered by `tests/Unit/Service/VerzuimloketServiceTest.php::testSuccessfulSendPersistsSentRecordWithHashedBsn` (phpunit); backend behaviour with no browser surface

#### Scenario: every record the adapter writes is one the register accepts
- GIVEN a sent melding, a matched retour, a retour whose kenmerk matches nothing, and a retried melding
- WHEN each record is handed to OpenRegister
- THEN each SHALL validate against the `verzuim_message` schema: a value that is not there is left out rather than written as null, and a retour that matches nothing carries no `meldingType`
- @e2e exclude covered by `tests/Unit/Service/VerzuimloketServiceTest.php::testSentRecordValidatesAgainstRegisterSchema`, `::testMatchedRetourRecordValidatesAgainstRegisterSchema`, `::testUnmatchedRetourRecordValidatesAgainstRegisterSchema` and `::testRetriedRecordValidatesAgainstRegisterSchema` (phpunit); backend behaviour with no browser surface

#### Scenario: one failing retry does not abort the sweep
- GIVEN two failed `verzuim_message` rows, one of which raises on retry
- WHEN `retryFailed()` runs
- THEN the failing row SHALL be logged and skipped while the other row is still retried
- @e2e exclude covered by `tests/Unit/Service/VerzuimloketServiceTest.php::testRetryFailedIsolatesAFailingRow` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-006: BSN hygiene — raw on the wire, hashed at rest

The outbound envelope MUST carry the pupil's raw BSN. The persisted
`verzuim_message` audit record MUST NEVER contain the raw BSN — it MUST be
SHA-256-hashed before the record is saved.

#### Scenario: the sent envelope carries the raw BSN but the audit record does not
- GIVEN an eerste-melding push with a raw BSN
- WHEN `sendMelding()` runs
- THEN the envelope handed to the provider SHALL contain the raw BSN
- AND the persisted `verzuim_message` record SHALL contain only a SHA-256 hash of it
- @e2e exclude covered by `tests/Unit/Service/VerzuimloketServiceTest.php::testTheProviderGetsTheRawBsnAndTheRecordOnlyItsHash` (phpunit); an eerste-melding with BSN 999999990 hands the provider an envelope containing it, and the persisted verzuim_message holds its SHA-256 bsnHash and the raw value nowhere

### Requirement: The retour acts as the Verzuimloket connection's account (REQ-020)

`POST /api/verzuimloket/retour` MUST authenticate a delivery against the `verzuimloket-webhook` consumer, as REQ-CM-020 of `consumer-management` describes, and MUST run every OpenRegister write as that consumer's account. A bad signature MUST answer 401. A missing connection, account or right MUST answer 503 and write nothing. A write OpenRegister refuses MUST answer 503, never 200. Ruben approved this model on 2026-10-04.

#### Scenario: A signed delivery without a session is stored as the connection's account

- GIVEN a `verzuimloket-webhook` consumer whose account may write `verzuim_message`
- WHEN DUO Verzuimloket posts a correctly signed delivery without a session
- THEN it is stored
- AND every write runs as that account
- @e2e exclude covered by `tests/Unit/Controller/XmlWebhooksConsumerTest.php::testASignedDeliveryIsStoredAsTheConnectionsAccount` (phpunit); backend behaviour with no browser surface

#### Scenario: A connection without a usable account answers 503

- GIVEN a `verzuimloket-webhook` consumer without an account
- WHEN a correctly signed delivery arrives
- THEN the answer is 503 and nothing is written
- @e2e exclude covered by `tests/Unit/Controller/XmlWebhooksConsumerTest.php::testAConnectionWithoutAnAccountAnswers503` (phpunit); backend behaviour with no browser surface

#### Scenario: A wrong signature answers 401

- GIVEN a `verzuimloket-webhook` consumer
- WHEN a delivery arrives signed with another secret
- THEN the answer is 401 and nothing is written
- @e2e exclude covered by `tests/Unit/Controller/XmlWebhooksConsumerTest.php::testAWrongSignatureAnswers401` (phpunit); backend behaviour with no browser surface
