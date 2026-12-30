---
status: done
---

# peppol-access-point-connector Specification

## Purpose

Integriq connects to the Peppol network through a certified Access Point
(AP) so sibling apps can look up Peppol participants, transmit UBL documents
(e-invoices, orders), and receive inbound documents without embedding an
AS4/Peppol client. It is an NL-infrastructure adapter in the same family as
`digikoppeling-adapter`: delivered as source/adapter configuration (ADR-017),
resolving AP credentials through the OpenRegister credential broker (ADR-007),
and integrating via CloudEvents (`events-cloudevents`) and the inbound
`webhook_signature` rule (`webhook-signing`). Per ADR-022 the Peppol
integration lives here; leaf apps (e.g. shillinq) consume it via events and its
REST surface. This capability owns the cross-app Peppol transport contract
(`nl.conduction.peppol.outbound.requested`,
`nl.conduction.peppol.delivery.status`, participant lookup).

@e2e exclude backend Peppol transport (SMP lookup, AP transmission, inbound webhook) — covered by PHPUnit/Newman, no browser UI

**OpenSpec changes**
- `peppol-access-point-connector` (done) — introduces the participant/SMP
  lookup endpoint, the `PeppolAccessPointProviderInterface` abstraction
  (`log`/sandbox + generic `rest` bindings), the event-driven outbound
  transmission path with a `peppol_transmission` status lifecycle, delivery-
  status CloudEvent emission, and the signed inbound receive webhook.
  Archived at `openspec/changes/archive/2026-07-12-peppol-access-point-connector/`.

## Requirements

### Requirement: Peppol participant / SMP lookup endpoint (REQ-001)

Integriq MUST expose `GET /api/peppol/participants/{peppolId}` that
resolves a Peppol participant identifier (`scheme:identifier`, e.g.
`0192:1234567890`) against the configured AP's SMP/directory and returns
`{exists: bool, supportedDocTypes: string[]}`. The lookup MUST be performed
through the selected `PeppolAccessPointProviderInterface` binding (REQ-002), so
a `log`/sandbox source answers from canned data and a `rest` source answers
from the live AP. A malformed `peppolId` (not `scheme:identifier`) MUST return
HTTP 400 with a descriptive error, never a 500. When the AP is unreachable the
endpoint MUST return a descriptive error response, not a 500 crash. The endpoint
is the production binding for shillinq's
`PeppolTransmissionAdapterInterface::lookupParticipant`.

#### Scenario: a registered participant returns its supported document types

- GIVEN a Peppol source and a participant `0192:1234567890` registered at the AP
- WHEN `GET /api/peppol/participants/0192:1234567890` is called
- THEN the response SHALL be `{exists: true, supportedDocTypes: [...]}` listing
  at least `ubl-invoice-2.1`
- @e2e exclude backend SMP lookup via provider — covered by PHPUnit/Newman, no browser UI

#### Scenario: an unregistered participant returns exists=false

- GIVEN a participant id not present in the AP directory
- WHEN the lookup endpoint is called
- THEN the response SHALL be `{exists: false, supportedDocTypes: []}`

#### Scenario: a malformed participant id is rejected with 400

- GIVEN a request for `GET /api/peppol/participants/not-a-peppol-id`
- WHEN the endpoint runs
- THEN the response SHALL be HTTP 400 with a descriptive error, not a 500

### Requirement: Access-point provider abstraction with log and generic-REST bindings (REQ-002)

The connector MUST define a `PeppolAccessPointProviderInterface`
(`lib/Service/Peppol/`) with at minimum `lookupParticipant(peppolId)` and
`submitDocument(recipientPeppolId, documentType, payload)` returning an AP
transmission id. A source's `configuration.provider` selects the binding:

- `log` — `LogPeppolAccessPointProvider`, a sandbox binding that performs no
  real network call, answers lookups from `configuration.mockParticipants`, and
  returns a synthetic `MOCK-PEPPOL-<n>` transmission id from `submitDocument`.
  It MUST NOT read any secret. It is the default for dev/CI and mirrors the
  `source-management` mock-mode convention.
- `rest` — `RestPeppolAccessPointProvider`, a generic REST AP binding driven by
  `configuration.baseUrl` and `authentication.credentialRef`; every outbound
  call MUST go through the credential broker (`BrokeredCallService`) so the AP
  API key is injected at call time and never stored in the source config.

The provider abstraction MUST be the single seam through which lookup and
transmission occur, so a new AP vendor is added by implementing the interface,
not by editing the transmission service.

#### Scenario: the log provider transmits without a network call or secret

- GIVEN a Peppol source with `configuration.provider: log`
- WHEN a document is submitted
- THEN a synthetic `MOCK-PEPPOL-<n>` transmission id SHALL be returned with no
  outbound HTTP call and no credential read
@e2e exclude partly covered by tests/Unit/Service/Peppol/LogPeppolAccessPointProviderTest.php::testSubmitDocumentReturnsIncrementingMockId (phpunit: the log provider answers a distinct synthetic `MOCK-PEPPOL-<n>` id from an empty source configuration). That it makes no outbound HTTP call is not asserted; the provider has no HTTP client to call.

#### Scenario: the rest provider brokers its API key

- GIVEN a Peppol source with `configuration.provider: rest`,
  `configuration.baseUrl`, and `authentication.credentialRef`
- WHEN a document is submitted
- THEN the outbound call SHALL be dispatched through the credential broker with
  the AP API key injected at call time
- AND the API key SHALL NOT appear in the source configuration, exports, or logs
@e2e exclude partly covered by tests/Unit/Service/Peppol/RestPeppolDispatchGoldenTest.php::testPostSendsJsonThroughTheBrokerInOrder (phpunit: a submission is dispatched through the credential broker by `credentialRef`, in the order has-reference, prepare, dispatch). That the key never reaches exports or logs is not asserted.

### Requirement: Event-driven outbound transmission with status lifecycle (REQ-003)

The connector MUST consume `nl.conduction.peppol.outbound.requested` events
(payload `{sourceApp, objectType, objectUri, recipientPeppolId, documentType,
payloadFileUri}`). On each event it MUST create a `peppol_transmission` OR
object with `status='queued'`, resolve the UBL payload from `payloadFileUri`,
and submit it via the selected provider (REQ-002). On a successful AP hand-off
it MUST record the AP `transmissionId` and move the transmission to `sent`. A
submission that throws MUST move the transmission to `failed` and follow the
existing retry machinery; a transmission that exhausts its retry budget MUST be
moved to the dead-letter surface (`dead-letter-replay`) for audited replay,
never silently dropped. Consuming the event MUST be idempotent per
`objectUri`+`documentType` so a redelivered request does not double-transmit.

#### Scenario: an outbound-requested event queues and transmits a document

- GIVEN a Peppol source and an emitted `nl.conduction.peppol.outbound.requested`
  for `recipientPeppolId=0192:1234567890`, `documentType=ubl-invoice-2.1`
- WHEN the connector consumes the event
- THEN a `peppol_transmission` SHALL be persisted `status='queued'` then `sent`
  carrying the AP `transmissionId`
@e2e exclude covered by tests/Unit/Service/PeppolTransmissionServiceTest.php::testHandleOutboundRequestedCreatesAndSendsTransmission (phpunit: the transmission is saved twice, queued then sent, and ends `sent` carrying the provider's transmission id).

#### Scenario: an exhausted transmission is dead-lettered, not dropped

- GIVEN an outbound transmission whose provider submission keeps failing
- WHEN the retry budget is exhausted
- THEN the transmission SHALL land on the dead-letter surface for audited replay
- AND its status SHALL be `failed`
@e2e exclude partly covered by tests/Unit/Service/PeppolTransmissionServiceTest.php::testHandleOutboundRequestedStaysDeadLetteredWhenBudgetExhausted (phpunit: a transmission with its attempts used up stays `failed` and is neither saved nor submitted again). That it shows on the dead-letter surface is not asserted here.

#### Scenario: a redelivered request does not double-transmit

- GIVEN an `nl.conduction.peppol.outbound.requested` already transmitted for
  a given `objectUri`+`documentType`
- WHEN the same event is delivered again
- THEN no second AP submission SHALL occur (idempotent)
@e2e exclude covered by tests/Unit/Service/PeppolTransmissionServiceTest.php::testHandleOutboundRequestedIsIdempotentForAlreadySentTransmission (phpunit: a request for an already sent transmission saves nothing, submits nothing and emits no event).

### Requirement: Delivery-status CloudEvents on every state change (REQ-004)

On every `peppol_transmission` state change the connector MUST emit a
`nl.conduction.peppol.delivery.status` CloudEvent with payload `{objectUri,
transmissionId, status, timestamp, detail}` where `status` is one of
`queued|sent|delivered|rejected|failed`. Status changes originate both from the
outbound path (REQ-003: `queued`→`sent`/`failed`) and from inbound AP callbacks
(REQ-005: `delivered`/`rejected`). Events MUST be produced through the existing
`EventService` fan-out so any subscriber (e.g. shillinq) receives them via the
standard subscription/delivery machinery.

#### Scenario: each transition emits exactly one delivery-status event

- GIVEN a transmission that goes `queued` → `sent` → `delivered`
- WHEN the three transitions occur
- THEN exactly three `nl.conduction.peppol.delivery.status` events SHALL be
  emitted, each carrying the same `transmissionId` and the new `status`

#### Scenario: a rejection carries a detail message

- GIVEN an AP callback reporting a rejected transmission with a reason
- WHEN the status event is emitted
- THEN its payload SHALL have `status='rejected'` and a non-empty `detail`

### Requirement: Inbound receive webhook that republishes AP callbacks as events (REQ-005)

The connector MUST expose `POST /api/peppol/inbound` that accepts AP delivery
callbacks and inbound-document notifications. The endpoint MUST be protected by
the existing `webhook_signature` rule (HMAC over the raw body, constant-time
compare, timestamp tolerance) so an unsigned or tampered callback is rejected
with HTTP 401 before any side effect. A verified delivery callback for a known
`transmissionId` MUST update the corresponding `peppol_transmission` status
(`delivered`|`rejected`) and thereby emit a `nl.conduction.peppol.delivery.status`
event (REQ-004). A verified inbound-document notification MUST be republished as
a CloudEvent (`nl.conduction.peppol.inbound.received`, payload carrying the
sender participant id, document type, and a payload reference) so consuming apps
can fetch and process it. A callback for an unknown `transmissionId` MUST be
recorded and MUST NOT 500.

#### Scenario: a signed delivery callback advances the transmission

- GIVEN a `peppol_transmission` in `sent` state and a correctly signed AP
  callback reporting delivered for its `transmissionId`
- WHEN `POST /api/peppol/inbound` receives it
- THEN the transmission SHALL become `delivered` and a delivery-status event
  SHALL be emitted

#### Scenario: an unsigned callback is rejected before any side effect

- GIVEN an inbound callback whose signature is missing or does not verify
- WHEN it arrives at the inbound endpoint
- THEN the response SHALL be HTTP 401
- AND no transmission SHALL change status and no event SHALL be emitted

#### Scenario: an inbound document is republished as a CloudEvent

- GIVEN a signed inbound-document notification from sender `0192:9999999999`
- WHEN it is received
- THEN a `nl.conduction.peppol.inbound.received` CloudEvent SHALL be emitted
  carrying the sender id, document type, and a payload reference

### Requirement: AP credentials brokered, never plaintext (REQ-006)

The AP API key / client secret MUST be resolved through the OpenRegister
credential broker via `authentication.credentialRef` and MUST NOT be stored as
plaintext in source configuration, exports, logs, or error messages (ADR-007).
When required key material cannot be supplied for the `rest` provider, the
connector MUST fail closed with an actionable configuration error and MUST NOT
fall back to a plaintext key. The `log` provider needs no secret and MUST remain
usable with none configured.

#### Scenario: the AP key is brokered and never appears in config or logs

- GIVEN a `rest` Peppol source configured with `authentication.credentialRef`
- WHEN a lookup or transmission is dispatched
- THEN the AP key SHALL be resolved through the credential broker
- AND the key SHALL NOT appear in source config, exports, logs, or errors

#### Scenario: absent key material fails closed with no plaintext fallback

- GIVEN a `rest` Peppol source whose `credentialRef` cannot supply the key
- WHEN a transmission is attempted
- THEN it SHALL fail with an actionable config error
- AND no plaintext-key fallback SHALL be used
@e2e exclude covered by tests/Unit/Service/Peppol/RestPeppolAccessPointProviderTest.php::testSubmitDocumentWithoutCredentialRefFailsClosed (phpunit: without a usable `credentialRef` the rest provider throws a provider exception and never dispatches).

### Requirement: The inbound webhook acts as the Peppol connection's account (REQ-020)

`POST /api/peppol/inbound` MUST authenticate a delivery against the `peppol-webhook` consumer, as REQ-CM-020 of `consumer-management` describes, and MUST run every OpenRegister write as that consumer's account. A bad signature MUST answer 401. A missing connection, account or right MUST answer 503 and write nothing. A write OpenRegister refuses MUST answer 503, never 200. Ruben approved this model on 2026-10-04.

#### Scenario: A signed callback without a session is stored as the connection's account

- GIVEN a `peppol-webhook` consumer whose account may write `peppol_transmission`
- AND a sent transmission
- WHEN the access point posts a correctly signed delivery callback without a session
- THEN the answer is 200
- AND the transmission is updated by that account
@e2e exclude covered by tests/Unit/Controller/PeppolWebhookConsumerTest.php::testASignedCallbackIsStoredAsTheConnectionsAccount (phpunit: answer 200, the transmission becomes `delivered` through an update by the connection's account, and the session user is restored afterwards).

#### Scenario: A connection without a usable account answers 503

- GIVEN a `peppol-webhook` consumer without an account
- WHEN a correctly signed callback arrives
- THEN the answer is 503 `peppol_account_unavailable`
- AND nothing is written
@e2e exclude covered by tests/Unit/Controller/PeppolWebhookConsumerTest.php::testAConnectionWithoutAnAccountAnswers503 (phpunit: answer 503 `peppol_account_unavailable`, no write to `peppol_transmission`, and an alert is raised).

#### Scenario: A wrong signature answers 401

- GIVEN a `peppol-webhook` consumer
- WHEN a callback arrives signed with another secret
- THEN the answer is 401 and nothing is written
@e2e exclude covered by tests/Unit/Controller/PeppolWebhookConsumerTest.php::testAWrongSignatureAnswers401 (phpunit: answer 401 and no write to `peppol_transmission`).

### Requirement: The outbound consumer reacts only to integriq's own event schema (REQ-007)

The outbound consumer MUST start a transmission for a created object whose register and schema are integriq's register and its `event` schema and whose `type` is `nl.conduction.peppol.outbound.requested`. It MUST compare the object's register and schema with their resolved ids and MUST also accept the slugs. It MUST ignore an object with the same `type` in any other register or schema. When the ids cannot be resolved it MUST log a warning and start nothing.

#### Scenario: shillinq hands over an e-invoice
- GIVEN shillinq saves an object in register `integriq`, schema `event`, with type `nl.conduction.peppol.outbound.requested` for invoice 2026-0142, and OpenRegister stamps numeric ids on it
- WHEN the object is created
- THEN a `peppol_transmission` for that invoice is queued
@e2e exclude covered by tests/Unit/Service/PeppolOutboundConsumerTest.php::testOwnEventWithNumericIdsStartsATransmission (phpunit: an own-register `event` object whose ids are numeric starts a transmission).

#### Scenario: another register carries the same type
- GIVEN an object in another app's register whose payload has type `nl.conduction.peppol.outbound.requested`
- WHEN the object is created
- THEN no transmission is queued
- @e2e exclude backend listener; covered by PHPUnit

### Requirement: The access point receives the UBL document itself (REQ-008)

Before submitting, the connector MUST read the UBL named by `payloadFileUri` when it names a Nextcloud file by id (`nextcloud-file:<id>`) or by absolute path, and MUST pass the document's content to the access point. A reference that cannot be read MUST move the transmission to `failed` with a reason that names the reference, and MUST follow the existing retry and dead-letter path.

#### Scenario: an invoice stored in Files is transmitted
- GIVEN shillinq stored the UBL of invoice 2026-0142 in Nextcloud Files and names it in `payloadFileUri`
- WHEN the transmission is submitted
- THEN the access point receives the XML of that file, and the transmission moves to `sent` with the access point's transmission id

#### Scenario: the reference cannot be read
- GIVEN a request whose `payloadFileUri` names a file that does not exist
- WHEN the transmission is submitted
- THEN the transmission is `failed` with "payload not readable" and the reference, and no call reaches the access point
@e2e exclude covered by tests/Unit/Service/PeppolTransmissionServiceTest.php::testUnreadableReferenceFailsWithoutCallingTheAccessPoint (phpunit: the transmission is `failed` with "payload not readable" and the reference, and the access point is never called).

### Requirement: An inbound document is stored where the receiving app can read it (REQ-009)

For a verified inbound-document notification, the connector MUST fetch the document from the access point with the brokered credential, store it as a file on a `peppol_inbound_document` object, and emit `nl.conduction.peppol.inbound.received` with the sender, the document type, `payloadReference` (that object's OpenRegister path), `payloadFileId` and `payloadFileName`. A failed fetch MUST leave the object `fetch-failed` for a retry, emit no event, and leave the webhook's answer unchanged.

#### Scenario: a supplier invoice arrives over Peppol
- GIVEN a signed notification that supplier `0106:12345678` sent an invoice
- WHEN `POST /api/peppol/inbound` receives it
- THEN a `peppol_inbound_document` holds the UBL as a file, and the emitted event names its path and file id, so shillinq can read the invoice
@e2e exclude covered by tests/Unit/Service/PeppolTransmissionServiceTest.php::testAnInboundDocumentIsStoredAndAnnouncedWithItsFile (phpunit: the fetched UBL is stored as a file on the `peppol_inbound_document` object, which becomes `stored`, and one event is emitted with the file).

#### Scenario: the access point fails on the fetch
- GIVEN a signed notification whose document fetch answers HTTP 500
- WHEN the notification is received
- THEN the webhook answers 200, the object is `fetch-failed`, and no inbound event is emitted until a retry succeeds
@e2e exclude covered by tests/Unit/Service/PeppolTransmissionServiceTest.php::testAFailedFetchLeavesTheRecordFetchFailedAndEmitsNothing (phpunit: an HTTP 500 on the fetch leaves the record `fetch-failed` with the access point's message, stores no file and emits no event).
