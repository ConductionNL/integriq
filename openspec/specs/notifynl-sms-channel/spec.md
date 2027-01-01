---
status: done
---

# notifynl-sms-channel Specification

## Purpose

Integriq gains a generic SMS channel so sibling apps (e.g. procest) can
send citizen notifications by SMS without embedding a gateway client of their
own. Per ADR-022 integrations live in integriq, not as nc-vue leaves and
not per-app. A narrow `SmsProviderInterface` (send + delivery-status lookup)
lets multiple gateway vendors implement the same contract; this change ships a
`log`/sandbox binding and a `notifynl` binding (NotifyNL — the NL government
notification service, a GOV.UK Notify fork) so MessageBird/Twilio adapters can
follow later without touching the dispatch service or the REST surface.


**OpenSpec changes**
- `notifynl-sms-channel` (done) — introduces the `SmsProviderInterface`
  abstraction (`log`/sandbox + `notifynl` REST bindings), the pure
  `PhoneNumberValidator`, `SmsDispatchService`'s send/poll/callback lifecycle,
  the `sms_message` status schema, and the `NotifyNlController` REST surface
  (`POST /api/notifynl/messages`, `GET /api/notifynl/messages/{id}`,
  `POST /api/notifynl/inbound`).
  Archived at `openspec/changes/archive/2026-07-13-notifynl-sms-channel/`.

## Requirements

### Requirement: Generic SMS provider contract (REQ-001)

Integriq MUST define an `SmsProviderInterface`
(`lib/Service/Sms/SmsProviderInterface.php`) with `getProviderId()`,
`getProviderName()`, `getConfigSchema()`, `send(sourceConfiguration, to, body,
options): DeliveryResult`, and `fetchStatus(sourceConfiguration,
providerMessageId): DeliveryResult`. `DeliveryResult` is an immutable value
object (`providerMessageId`, `status`, `detail`) whose `status` is one of
`queued|sent|delivered|failed` — the vocabulary every binding normalises its
own vendor-specific statuses onto, so the dispatch service and REST surface
never depend on a specific vendor's status strings. A source's
`configuration.provider` selects the binding at runtime, mirroring
`PeppolAccessPointProviderInterface` / `Psd2AggregatorProviderInterface`.

#### Scenario: the interface is the single seam for adding a new gateway vendor
@e2e exclude a code-structure rule (a new vendor plugs in via SmsProviderInterface and configuration.provider with no change to SmsDispatchService) with no screen of its own; asserted by PHPUnit

- GIVEN a future MessageBird or Twilio adapter
- WHEN it implements `SmsProviderInterface`
- THEN it SHALL be selectable via `configuration.provider` with no change to
  `SmsDispatchService` or `NotifyNlController`

### Requirement: Log and NotifyNL REST provider bindings (REQ-002)

The connector MUST ship two bindings: `LogSmsProvider` (`log`), a sandbox
binding that performs no real network call, needs no credential, and returns a
synthetic `MOCK-SMS-<n>` message id from `send()`; and `RestNotifyNlProvider`
(`notifynl`), a REST binding against NotifyNL's `POST /v2/notifications/sms`
and `GET /v2/notifications/{id}` endpoints. `log` MUST remain usable with no
configuration and MUST be the default when `configuration.provider` is absent.

#### Scenario: the log provider sends without a network call or secret
@e2e exclude a sandbox-provider rule (LogSmsProvider returns a MOCK-SMS-<n> id with no outbound HTTP call or credential read) with no screen of its own; asserted by PHPUnit

- GIVEN an SMS source with `configuration.provider: log`
- WHEN a message is sent
- THEN a synthetic `MOCK-SMS-<n>` id SHALL be returned with no outbound HTTP
  call and no credential read

### Requirement: NotifyNL REST provider with JWT-signed requests (REQ-003)

`RestNotifyNlProvider` MUST authenticate every request the way NotifyNL's real
API (a GOV.UK Notify fork) requires: a fresh HS256 JWT per request, payload
`{iss: serviceId, iat: now}`, signed with the API key's second UUID segment,
sent as `Authorization: Bearer <jwt>`. `send()` MUST post
`{phone_number, template_id, personalisation}` (plus `sms_sender_id` when
`configuration.senderId` is set) to `/v2/notifications/sms` and return the
provider's `id` as `providerMessageId` with `status=queued`. `templateId` MAY
be a logical name resolved via `configuration.templateMapping`. A non-2xx
upstream response or a transport failure MUST raise a descriptive
`SmsProviderException`, never a 500 crash. No `notifynl`/`gov-uk-notify` SDK
dependency is added — the two-endpoint contract is implemented directly against
`guzzlehttp/guzzle` and `web-token/jwt-framework` (both already app
dependencies).

#### Scenario: the rest provider signs a fresh JWT per request
@e2e exclude an outbound request property (HS256 JWT in the Authorization header to NotifyNL) observable only at an external system; asserted by PHPUnit on RestNotifyNlProvider

- GIVEN a NotifyNL source with a valid `authentication.encryptedApiKey`
- WHEN a message is sent
- THEN the request SHALL carry `Authorization: Bearer <jwt>` with `alg=HS256`
  and `iss` equal to the API key's service-id segment

#### Scenario: an upstream error is mapped, never a crash
@e2e exclude a PHP service call (non-2xx from NotifyNL mapped to SmsProviderException by RestNotifyNlProvider) with no screen of its own; asserted by PHPUnit

- GIVEN NotifyNL responds with a non-2xx status
- WHEN `send()` or `fetchStatus()` processes the response
- THEN a descriptive `SmsProviderException` SHALL be raised, not an unhandled 500

### Requirement: NotifyNL credential handling — encrypted at rest, never plaintext (REQ-004)

The NotifyNL API key MUST NOT be stored as plaintext in source configuration,
exports, logs, or error messages. It is stored at
`configuration.authentication.encryptedApiKey`, encrypted via Nextcloud's
`OCP\Security\ICrypto`, and decrypted in-process only for the instant needed to
sign each request's JWT. This is a deliberate, documented divergence from the
Peppol/PSD2 `credentialRef`/`BrokeredCallService` precedent: verified against
OpenRegister's `CredentialBrokerService::injectAuth()` at HEAD, the broker's
auth injection is a static single-placeholder substitution that unconditionally
discards any caller-supplied `Authorization` header — it can forward a raw,
static secret verbatim but cannot compute a derived, time-bound value such as a
per-request JWT. This is the same structural limit that already excludes
SOAP/async/TLS-client-cert sources from `credentialRef`'s "v1 scope"
(`BrokeredCallService::assertScopeGuards()`). See
`openspec/changes/archive/2026-07-13-notifynl-sms-channel/design.md` for the
full analysis. A missing or undecryptable credential MUST fail closed with an
actionable, secret-free error; there is no plaintext-key fallback.

#### Scenario: the API key never appears in config, exports, or logs
@e2e exclude a security property (the NotifyNL API key absent from config reads, exports, logs and errors) not observable in a page; asserted by PHPUnit

- GIVEN a NotifyNL source with `authentication.encryptedApiKey` set
- WHEN a message is sent or its status polled
- THEN the raw API key SHALL NOT appear in source configuration reads,
  exports, logs, or error messages

#### Scenario: a missing credential fails closed with no plaintext fallback
@e2e exclude a security property (no plaintext-key fallback when encryptedApiKey is missing) not observable in a page; asserted by PHPUnit on RestNotifyNlProvider

- GIVEN a NotifyNL source with no `authentication.encryptedApiKey`
- WHEN a send is attempted
- THEN it SHALL fail with an actionable config error and no plaintext-key
  fallback SHALL be used

### Requirement: E.164 phone validation with NL default region (REQ-005)

The connector MUST provide a pure, dependency-free `PhoneNumberValidator`
(`toE164()`, `isValidE164()`) that normalises a raw recipient number to E.164,
defaulting a bare national-format number (leading `0`) to a configurable
calling code (NL `31` by default). It MUST also accept already-E.164 numbers,
`00`-international-prefixed numbers, and the common `+31 (0)6...` display
convention (trunk-prefix hint in parentheses). A number that cannot be
normalised to valid E.164 MUST cause `SmsDispatchService::sendMessage()` to
fail before any provider call or persistence.

#### Scenario: a national-format NL number is normalised to E.164
@e2e exclude a pure data rule (PhoneNumberValidator::toE164 turns 0612345678 into +31612345678) with no screen of its own; asserted by PHPUnit

- GIVEN the raw number `0612345678`
- WHEN it is normalised with the default NL calling code
- THEN the result SHALL be `+31612345678`

#### Scenario: an unnormalisable number is rejected before any send
@e2e exclude a PHP service call (SmsDispatchService::sendMessage refuses a non-E.164 recipient before any provider call or sms_message write) with no screen of its own; asserted by PHPUnit

- GIVEN a recipient value that yields no valid E.164 candidate
- WHEN `sendMessage()` is called
- THEN it SHALL fail with a descriptive error and no `sms_message` record or
  provider call SHALL be made

### Requirement: Send endpoint consumable by sibling apps (REQ-006)

Integriq MUST expose `POST /api/notifynl/messages` as an authenticated
NC-session endpoint that sibling apps (e.g. procest) call directly — mirroring
`PeppolController::participants()`'s consumption pattern for shillinq. The
endpoint accepts `{to, body, templateId, personalisation, sourceApp,
objectUri}`, validates `to` to E.164, dispatches through the resolved
provider, persists an `sms_message` record, and returns it. It MUST be gated
by `ActionAuthService::requireAction()` (`sms.send`, default-deny to admin) per
ADR-023. A provider/config failure MUST return a descriptive 4xx/502 error
envelope, never a 500.

#### Scenario: a sibling app sends a templated SMS over REST
@e2e exclude an HTTP contract (POST /api/notifynl/messages returns id, providerMessageId and status) with no screen of its own; no send-SMS form exists, the API check is Newman's job

- GIVEN an authenticated session and a configured SMS source
- WHEN `POST /api/notifynl/messages` is called with `{to, templateId,
  personalisation}`
- THEN the response SHALL include the created `sms_message`'s `id`,
  `providerMessageId`, and `status`

### Requirement: Delivery-status polling and callback (REQ-007)

Integriq MUST expose `GET /api/notifynl/messages/{id}` (authenticated,
`sms.status` action) which polls the provider's `fetchStatus()` and persists
any status change, and `POST /api/notifynl/inbound`, a signed webhook (same
HMAC scheme as `webhook_signature`, mirroring `PeppolController::inbound()`)
that applies a verified provider delivery-status callback to the matching
`sms_message`. Every status change MUST emit
`nl.conduction.sms.delivery.status` via `EventService`. An unsigned/tampered
callback MUST be rejected 401 before any state change. A callback for an
unknown `providerMessageId` MUST be recorded and MUST NOT 500.

#### Scenario: polling picks up a delivered status
@e2e exclude an HTTP contract (GET /api/notifynl/messages/{id} polls fetchStatus and emits nl.conduction.sms.delivery.status) with no screen of its own; the API check is Newman's job

- GIVEN a message in `sent` state whose provider reports `delivered`
- WHEN `GET /api/notifynl/messages/{id}` is called
- THEN the message SHALL be persisted `status=delivered` and one
  `nl.conduction.sms.delivery.status` event SHALL be emitted

#### Scenario: an unsigned inbound callback is rejected before any side effect
@e2e exclude an HTTP contract (401 on an unsigned POST /api/notifynl/inbound) with no screen of its own; the API check is Newman's job

- GIVEN an inbound callback whose signature is missing or does not verify
- WHEN it arrives at `POST /api/notifynl/inbound`
- THEN the response SHALL be HTTP 401 and no message SHALL change status

### Requirement: The status callback acts as the NotifyNL connection's account (REQ-020)

`POST /api/notifynl/inbound` MUST authenticate a delivery against the `notifynl-webhook` consumer, as REQ-CM-020 of `consumer-management` describes, and MUST run every OpenRegister write as that consumer's account. A bad signature MUST answer 401. A missing connection, account or right MUST answer 503 and write nothing. A write OpenRegister refuses MUST answer 503, never 200. Ruben approved this model on 2026-10-04.

#### Scenario: A signed status callback without a session is stored as the connection's account
@e2e exclude a provider callback (signed POST /api/notifynl/inbound without a session answers 200 and writes as the notifynl-webhook account) from an external system; asserted by PHPUnit

- GIVEN a `notifynl-webhook` consumer whose account may write `sms_message`
- AND a sent message
- WHEN NotifyNL posts a correctly signed status callback without a session
- THEN the answer is 200
- AND the message is updated by that account

#### Scenario: A missing NotifyNL callback connection answers 503
@e2e exclude a provider callback (503 on POST /api/notifynl/inbound when the notifynl-webhook consumer or its right is missing) from an external system; asserted by PHPUnit

- GIVEN no `notifynl-webhook` consumer, or one whose account lacks `update` on `sms_message`
- WHEN a correctly signed callback arrives
- THEN the answer is 503 and nothing is written

#### Scenario: A wrong signature answers 401
@e2e exclude a provider callback (401 on POST /api/notifynl/inbound signed with another secret) from an external system; asserted by PHPUnit

- GIVEN a `notifynl-webhook` consumer
- WHEN a callback arrives signed with another secret
- THEN the answer is 401 and nothing is written

### Requirement: CM.com, MessageBird and Twilio send through the SMS provider seam (REQ-SMSP-001)

Integriq MUST offer SMS bindings with provider ids `cmcom`, `messagebird`
and `twilio`, each implementing `SmsProviderInterface`. Each MUST dispatch
through the OpenRegister credential broker from the source's
`authentication.credentialRef` and MUST fail closed when none is configured.
A send through any binding MUST write an `sms_message` naming the provider
and the source.

#### Scenario: a sibling app sends a reminder through MessageBird
@e2e tests/e2e/sms-providers.spec.ts
- GIVEN an enabled SMS source with provider `messagebird` and a brokered access key
- WHEN pipelinq posts a message to `/api/notifynl/messages` naming that source
- THEN MessageBird receives the message, and the SMS page lists it as sent through `messagebird` with its source
- e2e: `tests/e2e/sms-providers.spec.ts`

#### Scenario: a Twilio source without a credential sends nothing
- GIVEN an SMS source with provider `twilio` and no `credentialRef`
- WHEN a message is sent through it
- THEN no request leaves the instance, and the stored message is `failed` with a reason that names the missing credential
- @e2e exclude a fail-closed path with no screen of its own; covered by PHPUnit on TwilioSmsProvider

### Requirement: An unknown SMS provider value is refused (REQ-SMSP-002)

When an SMS source names a provider no binding answers to, the send MUST
fail and the stored `sms_message` MUST say which value was unknown. A source
with no provider value MUST keep using the log binding.

#### Scenario: a mistyped provider shows as a failure, not a success
@e2e tests/e2e/sms-providers.spec.ts
- GIVEN an SMS source whose provider is `twillio`
- WHEN a message is sent
- THEN the message is stored as `failed` naming `twillio`, and no message reports `sent`
- e2e: `tests/e2e/sms-providers.spec.ts`

### Requirement: A caller picks the SMS source, and the form picks the provider (REQ-SMSP-003)

The send MUST accept an optional `sourceSlug` and MUST refuse a slug that is
not an enabled source of type `sms`. Without it, the first enabled SMS
source MUST send, as today. The source form MUST offer a provider picker for
a source of type `sms`, built from `GET /api/sms/providers`.

#### Scenario: an administrator sets up a CM.com source
- GIVEN an administrator creating a source of type `sms`
- WHEN they open the provider picker
- THEN it offers log, NotifyNL, CM.com, MessageBird and Twilio, and picking CM.com shows the fields CM.com needs
- e2e: `tests/e2e/sms-providers.spec.ts`

#### Scenario: a slug that is not an SMS source is refused
@e2e exclude an HTTP contract (send with sourceSlug of a non-SMS source is refused naming the slug) with no screen of its own; no send-SMS form exists, the API check is Newman's job
- GIVEN a source `brp-haalcentraal` of type `api`
- WHEN a caller sends with `sourceSlug` `brp-haalcentraal`
- THEN the send is refused with a reason naming the slug, and nothing is sent

### Requirement: Vendor delivery status reaches the stored message (REQ-SMSP-004)

A delivery callback from CM.com, MessageBird or Twilio MUST arrive on a
route that carries a per-source token, compared in constant time, and MUST
also pass the vendor's signature check where the vendor signs. A checked
callback MUST update the `sms_message` it names and MUST leave an unknown id
unchanged. Polling MUST read the vendor's status where the vendor offers a
status read.

#### Scenario: a Twilio delivery receipt marks the message delivered
@e2e tests/e2e/sms-providers.spec.ts
- GIVEN a message sent through Twilio and a callback signed with the source's signing key
- WHEN Twilio posts the delivered status to the source's callback URL
- THEN the message shows `delivered` on the SMS page
- e2e: `tests/e2e/sms-providers.spec.ts`

#### Scenario: a forged callback changes nothing
@e2e exclude a security property (POST /api/sms/{provider}/status/{token} with a wrong token or signature refused before the body is read) not observable in a page; asserted by PHPUnit
- GIVEN a callback with a wrong token or a bad signature
- WHEN it arrives
- THEN it is refused before its body is read, and no message changes

### Requirement: NotifyNL sends e-mail and the send is logged per recipient (REQ-SMSP-005)

Integriq MUST send an e-mail through NotifyNL's `/v2/notifications/email`
with a template and personalisation, from `POST /api/notifynl/emails`
behind the `notifynl.email` action. Each send MUST be recorded in the
outbound message log on channel `notifynl` with NotifyNL's id as reference.
NotifyNL's delivery callback and status read MUST update that record.

#### Scenario: a case worker's app sends a NotifyNL mail
@e2e tests/e2e/sms-providers.spec.ts
- GIVEN an enabled NotifyNL source with a mail template mapped as `ontvangstbevestiging`
- WHEN dossiq posts an e-mail for that template and an address
- THEN NotifyNL receives it, and the outbound message log shows it handed over with NotifyNL's reference
- e2e: `tests/e2e/sms-providers.spec.ts`

#### Scenario: NotifyNL reports the mail delivered
- GIVEN a NotifyNL mail handed over
- WHEN NotifyNL's signed callback reports it delivered
- THEN the outbound message record shows the recipient delivered
- @e2e exclude a provider callback; covered by PHPUnit on NotifyNlController::inbound

#### Scenario: an invalid address is refused before sending
@e2e exclude an HTTP contract (POST /api/notifynl/emails refuses an address with no domain) with no screen of its own; no send-mail form exists, the API check is Newman's job
- GIVEN an address with no domain
- WHEN a caller posts an e-mail for it
- THEN the request is refused and nothing is sent or recorded

### Requirement: A vendor delivery receipt acts as the SMS status connection's account (REQ-SMSP-006)

`POST /api/sms/{provider}/status/{token}` MUST resolve the `sms-status-webhook` consumer, its account and that account's `read` and `update` rights on `sms_message` before it looks at the token, as REQ-CM-020 of `consumer-management` describes, and MUST run the source lookup and every OpenRegister write as that account. The route token and the vendor's signature, checked with the source's own signing key (REQ-SMSP-004), take the place of the connection's body signature, and MUST be checked before the first write. A missing connection, account or right MUST answer 503, alert the administrators and write nothing. A wrong token or a bad signature MUST answer 401. A write OpenRegister refuses MUST answer 503, never 200. No system context is used and RBAC stays on.

#### Scenario: A signed receipt without a session is stored as the connection's account
@e2e exclude a provider callback (signed POST /api/sms/{provider}/status/{token} without a session answers 200 and writes as the sms-status-webhook account) from an external system; asserted by PHPUnit

- GIVEN an `sms-status-webhook` consumer whose account may read and update `sms_message` and read the SMS sources
- AND a message sent through a Twilio source
- WHEN Twilio posts a correctly signed delivered status to the source's callback URL without a session
- THEN the answer is 200
- AND the source is found and the message updated by that account
- @e2e sms-providers::a-twilio-delivery-receipt-marks-the-message-delivered

#### Scenario: A missing SMS status connection answers 503
@e2e exclude a provider callback (503 and an admin alert on POST /api/sms/{provider}/status/{token} when the sms-status-webhook consumer or its right is missing) from an external system; asserted by PHPUnit

- GIVEN no `sms-status-webhook` consumer, or one whose account lacks `read` or `update` on `sms_message`
- WHEN a receipt arrives
- THEN the answer is 503, the administrators are alerted and nothing is written

#### Scenario: A refused write answers 503
@e2e exclude a provider callback (503 on POST /api/sms/{provider}/status/{token} when OpenRegister refuses the update) from an external system; asserted by PHPUnit

- GIVEN an `sms-status-webhook` consumer and a correctly signed receipt
- WHEN OpenRegister refuses the account's update of the message
- THEN the answer is 503, so the vendor delivers again
