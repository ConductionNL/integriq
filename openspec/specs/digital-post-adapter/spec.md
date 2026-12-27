# digital-post-adapter Specification

## Purpose
One provider seam for digital post: MijnOverheid Berichtenbox, Postex and a log binding. A fleet app asks for a send through a typed event (ADR-041), integriq tracks delivery and announces status changes, and inbound post feeds filinq's intake inbox. Digital post sends letters to citizens and businesses through such a provider; this spec also says which account stores those messages: a configured service account behind the `digital-post` consumer, never the user who happens to trigger the send, and a refusal when that account is missing.

## Requirements

### Requirement: One provider seam with log, Berichtenbox and Postex bindings (REQ-DPA-001)

Integriq MUST define `DigitalPostProviderInterface` with `getProviderId()`,
`getConfigSchema()`, `send()`, `status()` and `pollInbound()`, resolved by
`providerId` from the source configuration, with a `log` binding, a
`berichtenbox` binding over the Digikoppeling transport and a `postex` REST
binding. The Berichtenbox binding MUST refuse activation without a
PKIoverheid certificate and a sender OIN and MUST say which is missing.

#### Scenario: A source without a certificate cannot activate Berichtenbox
- GIVEN a digital post source with `providerId = berichtenbox` and no certificate
- WHEN an operator activates it
- THEN activation is refused with a message naming the certificate
- e2e: `tests/e2e/digital-post-source.spec.ts`

#### Scenario: The log binding answers delivered
- GIVEN a source with `providerId = log`
- WHEN a message is sent
- THEN the provider logs it and the message reaches `delivered`
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/DigitalPostProviderTest.php::testTheLogBindingAnswersDeliveredAndSaysSimulated` (phpunit); the log provider writes one digital-post.log.send line (subject, no recipient or body) and answers delivered, marked simulated

### Requirement: A send is a typed command with a tracked message (REQ-DPA-002)

Integriq MUST handle `DigitalPostSendRequestedEvent` by creating a
`digitalPostMessage` (`recipient`, `subject`, `body`, `attachments[]`,
`requestedBy`, lifecycle `queued`, `sent`, `delivered`, `read`, `failed`),
calling the source's provider, and answering the event's result slot with
the message id or a structured refusal. Every status change MUST dispatch
`DigitalPostDeliveredEvent` with the message id and `requestedBy`. A failed
send MUST keep the message and its attachments.

#### Scenario: dossiq sends a letter from a case
- GIVEN a case app dispatches `DigitalPostSendRequestedEvent` with a PDF and a BSN recipient
- WHEN integriq handles it against a mock-mode Berichtenbox source
- THEN a `digitalPostMessage` in `sent` exists, the result slot carries its id, and a later status poll moves it to `delivered` and dispatches `DigitalPostDeliveredEvent`

#### Scenario: A failed send keeps the letter
- GIVEN the provider answers an error
- WHEN the send runs
- THEN the message is `failed` with `lastError` set and the PDF still attached
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/DigitalPostServiceTest.php::testAFailedSendKeepsTheLetterAndItsAttachments` (phpunit); a refusing provider leaves the stored message failed with lastError set and its one PDF attachment kept, and the event carries the provider_refused refusal

### Requirement: Inbound post feeds the document intake inbox (REQ-DPA-003)

A scheduled job MUST call `pollInbound()` per active source and dispatch one
`IntakeDocumentReceivedEvent` with channel `digitalPost` per received item,
carrying the sender identity as metadata. Health per source (last send,
last error, queue depth) MUST be readable on the source page.

#### Scenario: A citizen reply arrives
- GIVEN a mock-mode Berichtenbox source with one inbound fixture
- WHEN the inbound job runs
- THEN one `IntakeDocumentReceivedEvent` with channel `digitalPost` was dispatched
- @e2e exclude background job; covered by PHPUnit with a recording dispatcher

### Requirement: Signing material is resolved by reference, never passed by value (REQ-DPA-004)

The Berichtenbox binding MUST accept a `certificateRef` and MUST resolve
signing material inside integriq through `PkiOverheidCredentialResolver`. It
MUST NOT accept a certificate or a private key as a method argument, a source
configuration value, or an app-config string. When the credential broker
cannot supply material, the send MUST fail closed with the broker's reason and
MUST NOT fall back to any local key.

#### Scenario: A send names a certificate reference, not a key
- GIVEN a Berichtenbox source configured with a `certificateRef`
- WHEN a send runs
- THEN the binding resolves the material through the credential resolver
- AND no certificate or key appears in the call arguments

#### Scenario: An unavailable broker fails closed
- GIVEN the credential broker cannot supply signing material
- WHEN a send runs
- THEN the send fails with the broker's reason
- AND no message reaches `sent`

### Requirement: The feature flag selects the binding, and a flagged instance without credentials refuses (REQ-DPA-005)

`logius.berichtenbox.feature_flag` MUST select the live Berichtenbox client
over the mock. The mock MUST NOT be reachable on an instance whose flag is
set. An instance with the flag set and no usable credentials MUST refuse a
send with a message naming what is missing, and MUST NOT serve the mock, so an
operator can never be shown a delivered status for a letter that never left
the instance.

#### Scenario: The flag actually changes the binding
- GIVEN `logius.berichtenbox.feature_flag` is `0`
- WHEN the client is resolved
- THEN it is the mock, and every send is reported as simulated
- AND WHEN the flag is `1` and credentials are present, the resolved client is the live one
- @e2e exclude covered by `tests/Unit/Adapters/AdaptersBindingsRegistrationTest.php::testAFlaggedClientFollowsItsFlag` (phpunit); the berichtenbox client factory resolves BerichtenboxClientMock for flag 0/false and BerichtenboxClientHttp for 1/TRUE, and BerichtenboxProviderTest::testAMockBackedSendSaysSimulated asserts the mock-backed send is reported as simulated

#### Scenario: Flag set and credentials missing is a refusal, not a simulation
- GIVEN the flag is `1` and no PKIoverheid certificate reference is configured
- WHEN an operator sends a letter
- THEN the send is refused with a message naming the missing certificate
- AND no message reaches `sent` or `delivered`
- e2e: `tests/e2e/digital-post-source.spec.ts`

### Requirement: One Berichtenbox code path, built on the client that ships (REQ-DPA-006)

The `berichtenbox` binding MUST be implemented over the existing
`lib/Adapters/Berichtenbox/BerichtenboxClient.php` contract and its mock.
Integriq MUST NOT carry a second, parallel Berichtenbox client. The catalog
descriptor `adapter:berichtenbox` MUST name the Logius product the binding
actually addresses and the credentials it requires.

#### Scenario: The binding uses the shipped client
- GIVEN the digital post provider registry resolves `berichtenbox`
- WHEN the binding sends
- THEN it calls the existing `BerichtenboxClient` contract
- AND no second Berichtenbox client class exists in the repo

#### Scenario: The catalog entry names the product and its credentials
- GIVEN an operator reads the connector catalog
- WHEN they open the Berichtenbox descriptor
- THEN it names the Logius product the binding addresses
- AND it names the OAuth credentials and the PKIoverheid certificate it needs
- e2e: `tests/e2e/digital-post-source.spec.ts`

### Requirement: Digital post is stored as its service account (REQ-DPA-007)

integriq MUST store and update every `digitalPostMessage` as the account of the one consumer with `authorizationType` `digital-post`, through OpenRegister's `ObjectService::runAs()`, and MUST restore the previous user afterwards, also on a failure. This holds for an interactive send, a send with no user session, and the status poll. The person who asked MUST stay in `requestedBy`. The `digitalPostMessage` and `outbound_message` schemas MUST grant create, read and update to the group `digitale-post-verzenders` (the letter and its outbound log row), and no other account, and the repair step MUST create that group and enrol the consumer's account. When there is no consumer, more than one, no account, an unknown or disabled account, or an account without the rights, integriq MUST refuse the send with code `no_service_account`, MUST NOT call the provider, MUST log the reason and MUST notify the administrators. No digital post write may run with RBAC off. An administrator MUST be able to pick the account in the admin settings, and a setup check MUST warn when a digital post source exists and the account is not usable. Approved by Ruben on 2026-10-07.

#### Scenario: A letter sent without a user session is stored as the service account

- **GIVEN** a digital post consumer whose account `digitalepost` is enabled and in `digitale-post-verzenders`
- **AND** nobody is signed in
- **WHEN** a sibling app dispatches `DigitalPostSendRequestedEvent`
- **THEN** the letter is stored and sent as `digitalepost`
- **AND** no user is signed in afterwards
- @e2e exclude background path without a browser, proven live on idp-live and by PHPUnit

#### Scenario: An interactive send keeps the person who asked

- **GIVEN** the same consumer and `behandelaar1` signed in
- **WHEN** dossiq sends a letter for `behandelaar1`
- **THEN** the letter is stored as `digitalepost` with `requestedBy` `behandelaar1`
- **AND** `behandelaar1` is signed in again afterwards
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/DigitalPostServiceAccountTest.php::testAnInteractiveSendKeepsThePersonWhoAsked` (phpunit); backend behaviour with no browser surface

#### Scenario: A missing or disabled account refuses the send out loud

- **GIVEN** no digital post consumer, or one whose account is disabled
- **WHEN** a sibling app dispatches `DigitalPostSendRequestedEvent`
- **THEN** the refusal reads code `no_service_account`
- **AND** the provider is not called and nothing is stored
- **AND** the reason is logged and the administrators get a notification
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/DigitalPostServiceAccountTest.php::testAMissingAccountRefusesTheSendOutLoud` (phpunit); backend behaviour with no browser surface

#### Scenario: The setup check names an unusable account

- **GIVEN** a source of type `digital-post` and no usable digital post account
- **WHEN** an administrator opens the overview
- **THEN** the setup check warns that digital post cannot be stored
- @e2e exclude covered by `tests/Unit/SetupCheck/DigitalPostAccountCheckTest.php::testADigitalPostSourceWithoutAUsableAccountWarns` (phpunit); with a digital-post source and no usable account the setup check answers a warning that digital post is refused and not stored, naming the reason and where to choose the account; the overview is Nextcloud's own page
