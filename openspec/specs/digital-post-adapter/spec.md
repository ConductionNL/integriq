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
- THEN a `digitalPostMessage` in `sent` exists, marked simulated, and the result slot carries its id
- AND a later status poll leaves it `sent` and dispatches no further `DigitalPostDeliveredEvent`, because the mock never reports a result; a letter reaches `delivered` only through the log binding or a live source
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/DigitalPostMockRoundTripTest.php` (phpunit); the real Berichtenbox provider over the mock client stores the letter `sent` and simulated, and a status poll changes nothing. Also `tests/Unit/Service/DigitalPost/DigitalPostServiceTest.php::testACaseAppSendsALetterAndGetsTheMessageId` (the message is stored queued then sent and the result slot carries its id) (phpunit)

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

### Requirement: The transport certificate is held encrypted and named by reference (REQ-DPA-004)

The Berichtenbox binding MUST NOT sign letters or SOAP requests, because the Logius interface does not accept a signature (Technische Aansluithandleiding MijnOverheid Berichtenbox 1.6.4, sections 3.2 and 6.2). It MUST authenticate by two-way TLS with a PKIoverheid certificate. The certificate and key for the WUS leg MUST be stored encrypted at rest through integriq's mTLS transport and named in the source by `certificateRef`. They MUST NOT appear in plain source configuration, an app-config string, a log line, an API response, or a plain method argument. A certificate that is missing, unreadable, expired or locked by a wrong passphrase MUST fail the send closed with that reason.

#### Scenario: A send names a certificate reference, not a key
- GIVEN a live Berichtenbox source with a `certificateRef` to an encrypted certificate
- WHEN a subscription check runs
- THEN the TLS client certificate is resolved through the mTLS transport
- AND no certificate or key appears in the call arguments, the log or the source API response
- @e2e exclude covered by `tests/Unit/Adapters/Berichtenbox/BerichtenboxCertificateReferenceTest.php::testTheCertificateTravelsOnlyAsTransportMaterial` and `::testTheSourceAnswerNamesTheReferenceAndNoMaterial` (phpunit); a live source with an encrypted certificate and a `certificateRef` fingerprint runs the subscription check through the real MtlsConfigResolver, the decrypted certificate and key reach only the mTLS transport's bundle, and neither they nor their ciphertexts appear in the call's URL and options or in `describe()`, which names the certificateRef; the WUS client takes no logger, so it has no log to leak into

#### Scenario: An unavailable broker fails closed
- GIVEN the mTLS transport cannot supply the certificate named by `certificateRef` (missing or unreadable material)
- WHEN a send runs
- THEN the send fails with that reason
- AND no message reaches `sent`
- @e2e exclude covered by `tests/Unit/Adapters/Berichtenbox/BerichtenboxTransportClientsTest.php::testAnUnusableCertificateFailsClosed` (phpunit); a source without usable certificate material refuses with CODE_NOT_CONFIGURED saying the PKIoverheid certificate cannot be used, and the mTLS transport is never called

#### Scenario: An expired certificate fails closed
- GIVEN a live Berichtenbox source whose certificate has expired
- WHEN a letter is sent
- THEN the send is refused with a reason naming the expired certificate
- AND nothing is posted to the ebMS adapter or to Logius
- @e2e exclude covered by `tests/Unit/Adapters/Berichtenbox/BerichtenboxValidatieClientTest.php::testAnUnusableCertificateIsNotConfigured` (phpunit); an expired certificate refuses the subscription check with CODE_NOT_CONFIGURED naming the expired certificate, and only the egress and certificate steps ran, so nothing was posted; BerichtenboxTransportClientsTest::testAnUnusableCertificateFailsClosed asserts the mTLS transport is never called

#### Scenario: Nothing is signed
- GIVEN a live Berichtenbox source
- WHEN a letter and a subscription check are sent to the fake provider
- THEN neither payload carries an XML signature or a WS-Security header
- @e2e exclude covered by `tests/Unit/Adapters/Berichtenbox/BerichtenboxLetterBuilderTest.php::testNothingIsSigned` (phpunit); the built letter batch has no ds: or wsse: element, and BerichtenboxTransportClientsTest::testTheSubscriptionCheckReadsEveryAnswer asserts the WUS request carries neither Security nor Signature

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

The `berichtenbox` binding MUST be implemented over the existing `lib/Adapters/Berichtenbox/BerichtenboxClient.php` contract, its mock, its refusing binding and one live binding. Integriq MUST NOT carry a second, parallel Berichtenbox client. The contract MUST NOT keep operations the Logius interface does not have: no webhook verification, no OAuth. The catalog descriptor `adapter:berichtenbox` MUST name the Logius product (MijnOverheid Berichtenbox), the interfaces (Digikoppeling ebMS and WUS) and what a connection needs (a Logius aansluiting, a PKIoverheid certificate with the sender's OIN, an ebMS adapter). It MUST NOT name OAuth credentials or a "BBK 1.7".

#### Scenario: The binding uses the shipped client
- GIVEN the digital post provider registry resolves `berichtenbox`
- WHEN the binding sends
- THEN it calls the existing `BerichtenboxClient` contract
- AND no second Berichtenbox client class exists in the repo
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/BerichtenboxProviderTest.php::testTheBindingUsesTheShippedClient` (phpunit); the provider takes the BerichtenboxClient contract, sends through it, and a scan of lib/ finds no second Berichtenbox client class

#### Scenario: The catalog entry names the product and its credentials
- GIVEN an operator reads the connector catalog
- WHEN they open the Berichtenbox descriptor
- THEN it names MijnOverheid Berichtenbox, Digikoppeling ebMS and WUS, the PKIoverheid certificate and the ebMS adapter
- AND it does not mention OAuth or BBK 1.7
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

### Requirement: The live binding speaks the interface Logius publishes (REQ-DPA-008)

With `logius.berichtenbox.feature_flag` set and a complete source, the Berichtenbox client MUST resolve to `BerichtenboxClientHttp`. It MUST deliver letters as a `GLOBE-R-BV-Request` batch through the operator's Digikoppeling ebMS adapter, over the adapter's REST API, with the `cpaId`, party ids, service and action from the source configuration. It MUST check subscriptions with WUS `ValidateAbonnementen` over integriq's mTLS transport. It MUST collect `GLOBE-R-BV-Result` messages and transport events from the adapter. A flagged source that lacks the adapter URL, the CPA values, the BerichtType mapping or the certificate MUST stay on the refusing binding and MUST name each missing value.

#### Scenario: The flag and a complete source select the live binding
- GIVEN the flag is `1` and the source has every required value
- WHEN the client is resolved
- THEN it is `BerichtenboxClientHttp`, and a send is not marked simulated
- @e2e exclude covered by `tests/Unit/Adapters/AdaptersBindingsRegistrationTest.php::testAFlaggedClientFollowsItsFlag` (phpunit); with the flag at 1 the factory resolves BerichtenboxClientHttp, and BerichtenboxProviderTest::testASubscribedLetterIsCheckedThenDelivered asserts the live send is not simulated

#### Scenario: A flagged source without an adapter refuses and says why
- GIVEN the flag is `1` and the source has no `adapterUrl`
- WHEN an operator sends a letter
- THEN the send is refused with a message naming the ebMS adapter
- AND no letter reaches `sent`
- e2e: `tests/e2e/digital-post-source.spec.ts`
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/BerichtenboxProviderTest.php::testAFlaggedSourceWithoutAnAdapterRefusesAndSaysWhy` (phpunit); the live client without adapterUrl/cpaId refuses (not simulated) with CODE_NOT_CONFIGURED, naming the ebMS adapter (adapterUrl) and saying nothing was sent

#### Scenario: A letter goes out as one batch with one letter
- GIVEN a live source pointed at the fake provider
- WHEN a letter is sent
- THEN the fake records one `POST messages` with action `GLOBE-R-BV-Request`
- AND its payload validates against the vendored `GLOBEBatchRequest.xsd` with one `Bericht`
- AND the `digitalPostMessage` stores `batchId`, `berichtId` as `providerReference`, and the adapter's message id
- @e2e exclude covered by `tests/Unit/Adapters/Berichtenbox/BerichtenboxTransportClientsTest.php::testALetterIsPostedAsAnEbmsMessageRequest` and `tests/Unit/Adapters/Berichtenbox/BerichtenboxLetterBuilderTest.php::testALetterValidatesAgainstTheLogiusSchema` and `tests/Unit/Service/DigitalPost/BerichtenboxProviderTest.php::testASubscribedLetterIsCheckedThenDelivered` (phpunit); one POST messages with action GLOBE-R-BV-Request, a batch the vendored XSD accepts, and batchId and providerReference stored

### Requirement: The subscription is checked before every send (REQ-DPA-009)

Before a letter is offered, the binding MUST ask `ValidateAbonnementen` for the recipient's BSN and the letter's BerichtType. When `isBerichtSturen` is `false`, the send MUST be refused with code `not_subscribed` and nothing MUST be sent. A WUS fault MUST refuse the send with the fault text. A subscription answer MUST NOT be used for a batch created more than 7 days later.

#### Scenario: A citizen who is not subscribed is refused before sending
- GIVEN the fake answers `isBerichtSturen = false` for the recipient
- WHEN dossiq sends a besluit to that BSN
- THEN the event carries refusal code `not_subscribed`
- AND the fake records no `POST messages`
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/BerichtenboxProviderTest.php::testANotSubscribedCitizenIsRefusedBeforeSending` (phpunit); with the subscription check answering false for the BSN the send is refused with CODE_NOT_SUBSCRIBED and deliver is never called

#### Scenario: A WUS fault is a refusal, not a send
- GIVEN the fake answers `ValidateAbonnementen` with an `ApplicationFault`
- WHEN a letter is sent
- THEN the send is refused with the fault text
- AND nothing is posted to the adapter
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/BerichtenboxProviderTest.php::testAWusFaultIsARefusalNotASend` (phpunit); an ApplicationFault from the subscription check refuses with CODE_SUBSCRIPTION_FAULT and the fault text, and deliver is never called

### Requirement: The letter is built to the official schema and its limits (REQ-DPA-010)

The binding MUST build every letter to the vendored Logius XSD and MUST validate it before sending. It MUST refuse, naming the field and the limit, a subject over 50 characters, a text over 4000 characters, a reference over 25 characters, more than two attachments, attachments over 500 kB together before base64, an attachment that is not a PDF, or a category with no BerichtType mapping. It MUST NOT truncate any field in silence. It MUST write line breaks as `\r\n` and give every URL a space before and after.

#### Scenario: A subject that is too long is refused, not cut
- GIVEN a letter whose subject has 51 characters
- WHEN it is sent through a live source
- THEN the send is refused with a message naming `Onderwerp` and the limit of 50
- AND the fake records no `POST messages`
- @e2e exclude covered by `tests/Unit/Adapters/Berichtenbox/BerichtenboxLetterBuilderTest.php::testASubjectThatIsTooLongIsRefusedNotCut` (phpunit); building a letter with a 51-character subject throws 'Onderwerp has 51 characters; the Berichtenbox takes at most 50' before anything is posted

#### Scenario: Attachments over 500 kB are refused
- GIVEN a letter with two PDFs of 300 kB each
- WHEN it is sent through a live source
- THEN the send is refused with a message naming the 500 kB limit
- @e2e exclude covered by `tests/Unit/Adapters/Berichtenbox/BerichtenboxLetterBuilderTest.php::testAttachmentsOver500KbAreRefused` (phpunit); two 300 kB PDFs make the builder refuse with 'at most 500 kB before base64'

#### Scenario: A category with no BerichtType is refused
- GIVEN a live source whose `berichtTypes` has no entry for `case-update`
- WHEN a case update is sent
- THEN the send is refused with a message naming the category
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/BerichtenboxProviderTest.php::testACategoryWithNoBerichtTypeIsRefused` (phpunit); a statutory letter on a live source without its BerichtType is refused naming the category, and the recorded client saw no call

### Requirement: Logius results decide the status, and a Berichtenbox letter is never read (REQ-DPA-011)

The status job MUST collect results and transport events once per live Berichtenbox source, as the digital post account. A result `Verwerkt` MUST move the letter to `delivered`. Every other result code MUST move it to `failed` with the code and the stage in `lastError`. A transport event `FAILED` or `EXPIRED` MUST move it to `failed`. A transport `DELIVERED` MUST leave it `sent`. A Berichtenbox letter MUST NOT be set to `read`. Each change MUST dispatch `DigitalPostDeliveredEvent`. A result MUST be marked processed at the adapter only after the letter is saved.

#### Scenario: A processed letter becomes delivered
- GIVEN a letter in `sent` and a fake result `Verwerkt` for its `berichtId`
- WHEN the status job runs with no user session
- THEN the letter is `delivered`, written by the digital post account
- AND `DigitalPostDeliveredEvent` was dispatched with the letter id
- @e2e exclude background job; covered by PHPUnit and the live proof against the fake

#### Scenario: A refused letter becomes failed with the Logius code
- GIVEN a letter in `sent` and a fake result `NietActiefOfGeabonneerd`
- WHEN the status job runs
- THEN the letter is `failed` and `lastError` names `NietActiefOfGeabonneerd`
- @e2e exclude background job; covered by PHPUnit

#### Scenario: No read status is invented
- GIVEN a delivered Berichtenbox letter
- WHEN the status job runs again
- THEN the letter stays `delivered`
- @e2e exclude background job; covered by PHPUnit

#### Scenario: A result is not lost when saving fails
- GIVEN a fake result `Verwerkt` and a letter save that fails
- WHEN the status job runs
- THEN the result is not marked processed at the adapter
- AND the next run applies it
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/DigitalPostServiceTest.php::testAStatusIsAcknowledgedOnlyOnceStored` (phpunit); with the letter save failing, pollStatuses stores nothing, acknowledges nothing to the provider and dispatches nothing; the next run stores the status and acknowledges ref-1

### Requirement: A live Berichtenbox source has no inbound post (REQ-DPA-012)

The Berichtenbox has no direction from citizen to organisation. `pollInbound()` on a live Berichtenbox source MUST return no items and MUST NOT call Logius or the adapter for inbound post. The mock's `inboundFixture` MUST stay reachable on a mock source only.

#### Scenario: The inbound job finds nothing on a live source
- GIVEN a live Berichtenbox source with an `inboundFixture` in its configuration
- WHEN the inbound job runs
- THEN no `IntakeDocumentReceivedEvent` is dispatched
- @e2e exclude background job; covered by PHPUnit

### Requirement: Tests and live proofs run against a fake built from the official files (REQ-DPA-013)

The repo MUST vendor the Logius XSD package and example messages with their source URL, download date and sha256. A test MUST fail when a vendored file changes without that record changing. The fake MUST validate every letter against the vendored XSD and answer with results that validate against the vendored response XSD. It MUST answer `ValidateAbonnementen` only to a client that presents a certificate from its test CA. Every proof run against the fake MUST say it ran against the fake.

#### Scenario: A letter the official schema rejects is rejected by the fake
- GIVEN a letter with `SoortGebruiker` other than `Burger` injected into the payload
- WHEN it reaches the fake
- THEN the fake answers `XmlValidatieTegenXsdValtNegatiefUit` for it
- @e2e exclude covered by `tests/fake/berichtenbox/test_fake.py::FakeTest::test_a_malformed_letter_is_rejected_as_logius_would` (python unittest, `python3 -m unittest test_fake` in tests/fake/berichtenbox); a letter with SoortGebruiker `Bedrijf` gets the result code XmlValidatieTegenXsdValtNegatiefUit, and the test fails when the fake stops refusing letters that fail the vendored XSD

#### Scenario: A changed vendored file is caught
- GIVEN a vendored XSD whose sha256 differs from its `SOURCE.md` entry
- WHEN the unit suite runs
- THEN a test fails naming the file
- @e2e exclude covered by `tests/Unit/Adapters/Berichtenbox/VendoredContractTest.php::testEveryVendoredSchemaMatchesItsRecordedHash` (phpunit); each vendored schema's sha256 is compared with its SOURCE.md entry and a mismatch fails with a message naming the file

#### Scenario: No client certificate, no answer
- GIVEN a WUS call to the fake without a client certificate
- WHEN it connects
- THEN the TLS handshake is refused
- @e2e exclude covered by `tests/fake/berichtenbox/test_fake.py::FakeTest::test_wus_without_a_client_certificate_is_refused` (python unittest, `python3 -m unittest test_fake` in tests/fake/berichtenbox); a WUS call without a client certificate fails the handshake while `test_wus_answers_per_bsn` gets an answer with the test CA's client certificate, and the refusal test fails when the fake stops requiring a client certificate

### Requirement: Opt-out and category rules run first and do not change (REQ-DPA-014)

The opt-out list and its category rules MUST run before the subscription check, exactly as they do for every digital post provider. The subscription check MUST NOT replace, relax or record into the opt-out list. A refusal for an opt-out MUST keep code `opted-out`, and a refusal for a missing subscription MUST use `not_subscribed`, so the sending app can tell them apart.

#### Scenario: An opted-out case update is refused before the subscription check
- GIVEN a recipient opted out at instance scope
- WHEN a case update is sent through a live Berichtenbox source
- THEN the send is refused with `opted-out`
- AND the fake records no `ValidateAbonnementen` call
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/DigitalPostServiceTest.php::testAnInstanceWideOptOutRefusesACaseUpdateBeforeTheProvider` (phpunit); an instance-scope opt-out refuses a case update with opted-out before the Berichtenbox provider's send (which runs ValidateAbonnementen) is called, and nothing is stored

#### Scenario: A besluit overrides the opt-out and still needs a subscription
- GIVEN a recipient opted out at instance scope and not subscribed in the fake
- WHEN a besluit is sent through a live Berichtenbox source
- THEN the send is refused with `not_subscribed`
- AND the opt-out log records the override as it does today
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/DigitalPostServiceTest.php::testABesluitOverridesTheOptOutAndStillNeedsASubscription` (phpunit); an instance-wide opt-out does not stop a besluit, the provider's not_subscribed refusal comes through as the event refusal, and the override is logged
