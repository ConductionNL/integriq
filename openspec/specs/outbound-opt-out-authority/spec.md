# outbound-opt-out-authority Specification

## Purpose
integriq is the one place that decides whether a message to a person may go out. Every integriq sender, and every sibling app through a public event, asks this list before it sends; it records opt-outs per channel and purpose, keeps a log of suppressions and overrides, and serves the unsubscribe link.

## Requirements

### Requirement: Every integriq sender asks the opt-out list before it sends (REQ-OOA-001)

Before integriq sends a message to a person, it MUST ask `OptOutRegistry` for a decision. This MUST hold for the NotifyNL SMS send, the intake reply, the digital post send, and a delivery request that names a personal recipient. A decision of `send: false` MUST stop the send and MUST be reported to the caller with the decision code. This implements REQ-OSI-004 of `outbound-sender-identity-and-deliverability` and the fleet contract in ConductionNL/hydra `openspec/changes/opt-out-before-send` (REQ-CMO-001, REQ-CMO-002). Approved by Ruben on 2026-10-05.

#### Scenario: An SMS to an opted-out number is refused

- **GIVEN** an instance-wide opt-out for `+31612345678`
- **WHEN** a user posts a `service` SMS to `0612345678` on `/api/notifynl/messages`
- **THEN** no provider send happens
- **AND** the answer is 409 with `error: opted-out`
- @e2e exclude covered by `tests/Unit/Service/SmsDispatchServiceTest.php::testSendMessageRefusesAnOptedOutNumber` (phpunit); backend behaviour with no browser surface

#### Scenario: An intake reply is asked as a reply

- **GIVEN** an instance-wide opt-out for the sender of an intake message
- **WHEN** a handler replies to that message
- **THEN** integriq decides with category `reply` and the intake message as `inReplyTo`
- **AND** the reply is sent, because an opt-out does not stop a direct reply (REQ-OOA-009)
- @e2e exclude covered by `tests/Unit/Intake/IntakeReplyServiceGateTest.php::testAnIntakeReplyPassesTheSendersOwnOptOut` (phpunit); backend behaviour with no browser surface

#### Scenario: A digital post case update to an opted-out recipient is refused

- **GIVEN** a case opt-out for a recipient on case `Z-2026-001`
- **WHEN** `DigitalPostSendRequestedEvent` arrives with category `case-update` and that case
- **THEN** the provider is not called
- **AND** the event is handled with refusal code `opted-out`
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/DigitalPostServiceTest.php::testADigitalPostCaseUpdateToAnOptedOutRecipientIsRefused` (phpunit); backend behaviour with no browser surface

#### Scenario: A digital post besluit goes out despite an opt-out

- **GIVEN** an instance-wide opt-out for a recipient
- **WHEN** `DigitalPostSendRequestedEvent` arrives with category `besluit`
- **THEN** the provider sends the letter without an unsubscribe link
- **AND** the opt-out log holds an `override` entry
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/DigitalPostServiceTest.php::testADigitalPostBesluitGoesOutDespiteAnOptOut` (phpunit); backend behaviour with no browser surface

### Requirement: Sibling apps ask through a public decision event (REQ-OOA-002)

integriq MUST publish `OCA\Integriq\Event\OutboundSendDecisionRequestedEvent` and MUST answer it synchronously through a listener. The event MUST accept a batch of recipients with one channel and one category, and MUST return one decision per recipient with `send`, `overridden`, `code`, `reason` and the unsubscribe material. The listener MUST set the event handled only when it answered every recipient. When it cannot answer, it MUST leave the event unhandled. The decision MUST read integriq's own table and MUST NOT depend on the acting user.

#### Scenario: A batch is answered per recipient

- **GIVEN** opt-outs for two of five addresses
- **WHEN** OpenRegister dispatches the event with the five addresses and category `service`
- **THEN** the event is handled
- **AND** two decisions read `send: false` with code `opted-out` and three read `send: true` with code `allowed`
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testABatchIsAnsweredPerRecipient` (phpunit); backend behaviour with no browser surface

#### Scenario: The answer does not depend on who asks

- **GIVEN** an opt-out for an address
- **WHEN** the event is dispatched from a background job with no user session
- **THEN** the decision reads `send: false`
- @e2e exclude background path, covered by PHPUnit

#### Scenario: A listener failure leaves the event unhandled

- **GIVEN** the opt-out table cannot be read
- **WHEN** a sibling app dispatches the event
- **THEN** the event is not handled
- @e2e exclude covered by `tests/Unit/EventListener/OutboundSendDecisionRequestedListenerTest.php::testAListenerFailureLeavesTheEventUnhandled` (phpunit); backend behaviour with no browser surface

### Requirement: Sibling apps record wishes through a public change event (REQ-OOA-003)

integriq MUST publish `OCA\Integriq\Event\OptOutChangeRequestedEvent` and MUST record each request in `integriq_opt_outs`. The event MUST accept the states `opted-out` and `opted-in`, the scopes `instance`, `channel`, `case` and `list`, and for `opted-in` a lawful basis and evidence. A request with a `legacyRef` that is already recorded MUST NOT write again and MUST return the existing record id. Every recorded change MUST write a `change` entry to the opt-out log.

#### Scenario: A STOP keyword becomes a channel opt-out

- **WHEN** pipelinq dispatches the event with address `+31612345678`, state `opted-out`, scope `channel`, channel `sms`
- **THEN** the table holds one `opted-out` row for that number on `sms`
- **AND** the log holds one `change` entry with source app `pipelinq`
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testAStopKeywordBecomesAChannelOptOut` (phpunit); backend behaviour with no browser surface

#### Scenario: A START keyword lifts the channel opt-out

- **GIVEN** an `opted-out` row for `+31612345678` on `sms`
- **WHEN** pipelinq dispatches the event with state `opted-in` on the same scope and channel
- **THEN** the row reads `opted-in`
- **AND** the log keeps the earlier `opted-out` change
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testStopThenStartLeavesOneOptedInRow` (phpunit); backend behaviour with no browser surface

#### Scenario: A migrated record is written once

- **GIVEN** a row recorded with `legacyRef` `pq-123`
- **WHEN** the event arrives again with `legacyRef` `pq-123`
- **THEN** the table gains no row and the event returns the existing id
- @e2e exclude covered by `tests/Unit/EventListener/OutboundSendDecisionRequestedListenerTest.php::testOptOutChangeMigratedRecordIsWrittenOnce` (phpunit); backend behaviour with no browser surface

### Requirement: The exempt categories are a fixed floor (REQ-OOA-004)

integriq MUST treat `besluit`, `statutory`, `account` and `security` as exempt. The category decides, never the channel: a digital post `besluit` is sent, a digital post `case-update` respects opt-outs. It MUST accept `ontvangstbevestiging` and `invordering` as aliases of `statutory`. A value of `outbound.protected_categories` MUST NOT remove a floor category and MUST NOT add a category outside the floor. integriq MUST treat an empty or unknown category as `service` and MUST log a warning naming the source app.

#### Scenario: Config cannot remove besluit

- **GIVEN** `outbound.protected_categories` holds `["statutory"]`
- **WHEN** integriq decides on a `besluit` for an opted-out address
- **THEN** the decision reads `send: true` and `overridden: true`
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testConfigCannotRemoveBesluit` (phpunit); backend behaviour with no browser surface

#### Scenario: Config cannot make reminders exempt

- **GIVEN** `outbound.protected_categories` holds `["reminder"]`
- **WHEN** integriq decides on a `reminder` for an opted-out address
- **THEN** the decision reads `send: false`
- **AND** integriq logs a warning about the ignored value
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testConfigCannotMakeRemindersExempt` (phpunit); backend behaviour with no browser surface

### Requirement: Marketing needs recorded consent (REQ-OOA-005)

When a request sets `requiresConsent`, integriq MUST allow a recipient only when an `opted-in` row matches on the channel, or on the list when a list ref is given. A channel row MUST NOT open a list, and a list row MUST NOT open a channel. The lawful basis `imported` MUST NOT permit a send. The basis `soft-opt-in` MUST permit a send only when its evidence records that an objection was offered. Any matching `opted-out` row MUST win over an `opted-in` row.

#### Scenario: A list consent does not open the channel

- **GIVEN** an `opted-in` row on list `nieuws` for `jan@example.nl`
- **WHEN** pipelinq asks for a `marketing` email to `jan@example.nl` with no list ref
- **THEN** the decision reads `send: false` with code `no-consent`
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testAListConsentDoesNotOpenTheChannel` (phpunit); backend behaviour with no browser surface

#### Scenario: An imported consent does not permit a send

- **GIVEN** an `opted-in` row with lawful basis `imported`
- **WHEN** pipelinq asks for a `marketing` email to that address
- **THEN** the decision reads `send: false` with code `no-consent`
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testTheLawfulBasisMustPermitTheSend` (phpunit); backend behaviour with no browser surface

### Requirement: The unsubscribe link fits the channel and changes nothing on GET (REQ-OOA-006)

For a non-exempt decision, integriq MUST return unsubscribe material: a link, a one-click URL, an SMS text and the email headers. The SMS text MUST be at most 50 characters. Following the link with GET MUST show a confirmation and MUST NOT write. A POST to the same URL MUST write the opt-out and MUST answer 200 without a redirect. Tokens of version 1 and 2 MUST keep working as case stops. For an exempt decision, integriq MUST return no unsubscribe material. This implements REQ-OSI-005.

#### Scenario: A GET does not unsubscribe

@e2e tests/e2e/unsubscribe-link.spec.ts
- **GIVEN** a valid version 3 link for a channel stop
- **WHEN** the link is fetched with GET
- **THEN** the page asks for confirmation
- **AND** the table gains no row

#### Scenario: A one-click POST unsubscribes

- **GIVEN** a valid version 3 link for a channel stop
- **WHEN** a mail provider posts `List-Unsubscribe=One-Click` to it
- **THEN** the answer is 200 with no redirect
- **AND** the table holds an `opted-out` row for that address and channel
- @e2e exclude covered by `tests/Unit/Outbound/UnsubscribeLinkTest.php::testAOneClickPostIsRecordedAsOneClick` (phpunit); backend behaviour with no browser surface

#### Scenario: The SMS text is short

- **WHEN** integriq decides on a `service` SMS for an address with no opt-out
- **THEN** the returned SMS text is at most 50 characters
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testTheSmsTextIsShort` (phpunit); backend behaviour with no browser surface

#### Scenario: An old case link still works

@e2e tests/e2e/unsubscribe-link.spec.ts
- **GIVEN** a version 2 link minted before this change
- **WHEN** the recipient confirms on the page
- **THEN** the table holds a case opt-out for that address and case

### Requirement: Suppressions and overrides are logged (REQ-OOA-007)

integriq MUST write an append-only entry to `integriq_opt_out_log` for every suppressed recipient, every exempt override and every recorded change. Each entry MUST name the source app, category, channel and correlation id. For allowed recipients integriq MUST write one count entry per batch. The log MUST be readable by administrators only. Entries MUST be kept for 7 years and then deleted. Approved by Ruben on 2026-10-05.

#### Scenario: A batch with one suppression

- **GIVEN** a batch of 500 addresses of which 1 opted out
- **WHEN** a sibling app asks with correlation id `c-1`
- **THEN** the log holds one `suppressed` entry and one `allowed-count` entry of 499 for `c-1`
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testABatchWithOneSuppressionWritesTwoLogRows` (phpunit); backend behaviour with no browser surface

#### Scenario: Entries older than 7 years are deleted

- **GIVEN** one log entry 7 years and 1 day old and one 6 years old
- **WHEN** the daily retention job runs
- **THEN** only the older entry is gone
- @e2e exclude background job, covered by PHPUnit

### Requirement: A digital post recipient is never stored as a plain BSN (REQ-OOA-008)

When the channel is digital post and the recipient is a BSN, integriq MUST store and match the opt-out under `bsn:` and an HMAC-SHA256 of the BSN with an instance secret. The plain BSN MUST NOT be written to the opt-out table, the log or the unsubscribe token. Approved by Ruben on 2026-10-05.

#### Scenario: A Berichtenbox opt-out holds no BSN

- **GIVEN** a digital post `case-update` to BSN `999993653`
- **WHEN** the recipient follows the link and confirms
- **THEN** the table row's address starts with `bsn:` and does not contain `999993653`
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testADigitalPostOptOutHoldsNoBsn` (phpunit); backend behaviour with no browser surface

### Requirement: A direct reply to a citizen's message passes an opt-out (REQ-OOA-009)

integriq MUST allow a message with category `reply` and an `inReplyTo` reference whatever the recipient's opt-outs say, and MUST return no unsubscribe material for it. It MUST read a `reply` without `inReplyTo` as `service`. The intake reply MUST send as `reply` with the intake message uuid as `inReplyTo`. An opt-out covers updates and messages integriq or a sibling app starts. Approved by Ruben on 2026-10-05.

#### Scenario: An opted-out citizen gets the answer to their own question

- **GIVEN** an instance-wide opt-out for the sender of an intake message
- **WHEN** a handler replies to that message
- **THEN** the adapter sends the reply without an unsubscribe link
- @e2e exclude covered by `tests/Unit/Intake/IntakeReplyOptOutTest.php::testAnOptedOutCitizenGetsTheAnswerToTheirOwnQuestion` (phpunit); backend behaviour with no browser surface

#### Scenario: A reply without a reference is treated as an update

- **GIVEN** an instance-wide opt-out for an address
- **WHEN** a sibling app asks with category `reply` and no `inReplyTo`
- **THEN** the decision reads `send: false` with code `opted-out`
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testAReplyWithoutAReferenceIsAnUpdate` (phpunit); backend behaviour with no browser surface

### Requirement: Contact erasure keeps the opt-out (REQ-OOA-010)

When a sibling app erases a contact, integriq MUST accept `OptOutChangeRequestedEvent` with state `erase-contact` and a `contactRef`. It MUST clear `contact_ref` and `evidence` on every row for that contact, MUST keep the address and the state, and MUST write a `change` log entry without the evidence. Approved by Ruben on 2026-10-05.

#### Scenario: An erased contact stays opted out

- **GIVEN** an `opted-out` row for `jan@example.nl` with contact ref `c-1` and evidence
- **WHEN** pipelinq erases contact `c-1`
- **THEN** the row still reads `opted-out` for `jan@example.nl`
- **AND** its contact ref and evidence are empty
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testAnErasedContactStaysOptedOut` (phpunit); backend behaviour with no browser surface

### Requirement: An opt-out stops only its own purpose (REQ-OOA-011)

integriq MUST store a purpose on every opt-out and consent row and MUST read it when it decides. The purpose `marketing` MUST cover the category `marketing` only. The purpose `service` MUST cover `case-update`, `reminder` and `service`. An empty purpose MUST cover every non-exempt category. A row without a purpose, including every row written before this requirement, MUST be read as an empty purpose. A purpose given as a category name MUST be normalised to its group, and an unknown purpose MUST be stored as empty. The dedupe key MUST include the purpose when it is set. A version 3 unsubscribe link MUST carry the purpose of the message it was sent with. Choosing to stop everything MUST write an instance opt-out with an empty purpose. The exempt categories and `reply` MUST keep their rules whatever the purpose.

#### Scenario: A marketing unsubscribe leaves reminders running

- **GIVEN** a channel opt-out for `piet@example.org` on `email` with purpose `marketing`
- **WHEN** a sender asks for a `marketing` email to that address
- **THEN** the decision reads `send: false` with code `opted-out`
- **AND** a `reminder` email to the same address reads `send: true` with code `allowed`
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutPurposeTest.php::testAMarketingOptOutLeavesRemindersRunning` (phpunit); backend behaviour with no browser surface

#### Scenario: A service opt-out stops case updates and reminders, not marketing

- **GIVEN** a channel opt-out for `piet@example.org` on `email` with purpose `service`
- **WHEN** a sender asks for a `case-update` and a `reminder` email
- **THEN** both read `send: false` with code `opted-out`
- **AND** a `marketing` email with recorded consent reads `send: true`
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutPurposeTest.php::testAServiceOptOutLeavesConsentedMarketing` (phpunit); backend behaviour with no browser surface

#### Scenario: Stop everything stops every non-exempt message and no besluit

- **GIVEN** an instance opt-out for `piet@example.org` with an empty purpose
- **WHEN** a sender asks for a `marketing`, a `reminder` and a `besluit` email
- **THEN** `marketing` and `reminder` read `send: false`
- **AND** `besluit` reads `send: true` with code `exempt-override`
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutPurposeTest.php::testStopEverythingStillLetsABesluitThrough` (phpunit); backend behaviour with no browser surface

#### Scenario: A row written before purposes stops everything

- **GIVEN** an instance opt-out row with no purpose, written by the earlier unsubscribe link
- **WHEN** a sender asks for a `marketing` and a `reminder` email to that address
- **THEN** both read `send: false` with code `opted-out`
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutPurposeTest.php::testARowWithoutAPurposeStopsEverything` (phpunit); backend behaviour with no browser surface

#### Scenario: A marketing and an everything opt-out are two rows

- **GIVEN** a channel opt-out on `email` with purpose `marketing`
- **WHEN** the same address opts out on the same channel with an empty purpose
- **THEN** the table holds two rows for that address and channel
- **AND** when pipelinq records a marketing opt-in for that address, only the marketing row changes
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutPurposeTest.php::testAMarketingAndAnEverythingOptOutAreTwoRows` (phpunit); backend behaviour with no browser surface

#### Scenario: The link in a marketing mail stops marketing

@e2e tests/e2e/unsubscribe-link.spec.ts
- **GIVEN** an allowed `marketing` email to `piet@example.org`
- **WHEN** Piet posts `choice=this` to the link in that mail
- **THEN** the table holds a row with purpose `marketing`
- **AND** the page says newsletters and campaigns stop, and statutory notices still arrive

### Requirement: A probe answers without writing (REQ-OOA-012)

`OutboundSendDecisionRequestedEvent` MUST accept a `probe` flag as its last constructor argument, default false, and MUST expose it through `isProbe()`. A probe MUST return the same `send`, `code` and `reason` as a real ask with the same input. A probe MUST return no unsubscribe material. A probe MUST NOT write any opt-out log entry and MUST NOT store a short link. A real ask MUST keep logging as before.

#### Scenario: A probe on an opted-out address writes no log row

- **GIVEN** a channel opt-out for `+31612345678` on `sms`
- **WHEN** pipelinq dispatches the event with that address, category `service` and `probe: true`
- **THEN** the decision reads `send: false` with code `opted-out`
- **AND** the opt-out log holds no new entry
- @e2e exclude covered by `tests/Unit/EventListener/OutboundSendDecisionRequestedListenerTest.php::testAProbeWritesNoLogRow` (phpunit); backend behaviour with no browser surface

#### Scenario: A probe on an allowed address mints nothing

- **GIVEN** no opt-out for `+31687654321`
- **WHEN** the event is dispatched for that address on `sms` with `probe: true`
- **THEN** the decision reads `send: true` with `unsubscribe: null`
- **AND** the short link table and the opt-out log hold no new row
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testAProbeOnAnAllowedAddressMintsNothing` (phpunit); backend behaviour with no browser surface

#### Scenario: A real ask still logs

- **GIVEN** a channel opt-out for `+31612345678` on `sms`
- **WHEN** the event is dispatched without `probe`
- **THEN** the opt-out log holds one new `suppressed` entry
- @e2e exclude covered by `tests/Unit/EventListener/OutboundSendDecisionRequestedListenerTest.php::testARealAskStillLogs` (phpunit); backend behaviour with no browser surface

### Requirement: An erasure redacts the earlier log entries (REQ-OOA-013)

When integriq erases a contact (`erase-contact`), it MUST redact every earlier `integriq_opt_out_log` entry whose address is one of the erased rows' addresses. A redacted entry MUST keep its id, `at`, `kind`, `category`, `channel` and the decision fields of its detail (`state`, `previousState`, `keptState`, `scope`, `code`). Its address MUST be replaced by a keyed hash of the address, its correlation id MUST be emptied, and the rest of its detail (`ref`, `source`, `lawfulBasis`, `evidence`, `optOutId`) MUST be removed. The erasure's own `change` entry MUST carry the hashed key, never the address. Entries written after the erasure stay append-only. An address that is already a hashed BSN keeps its key. Approved by Ruben on 2026-10-07.

#### Scenario: The earlier entries no longer show the address

- **GIVEN** a `change` entry for `jan@example.nl` with source `voorkeuren-formulier` and evidence `{"form":"voorkeuren"}`
- **AND** a `suppressed` entry for `jan@example.nl`
- **WHEN** pipelinq erases contact `c-1`, whose row holds `jan@example.nl`
- **THEN** no log entry holds `jan@example.nl`, the source or the evidence
- **AND** both entries keep their kind, date and decision, under the same hashed key
- **AND** the erasure's own entry carries that hashed key
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testAnErasureRedactsTheEarlierLogEntries` (phpunit); backend behaviour with no browser surface

#### Scenario: Another person's entries are untouched

- **GIVEN** log entries for `kees@example.nl`
- **WHEN** contact `c-1` (`jan@example.nl`) is erased
- **THEN** the entries for `kees@example.nl` are unchanged
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testAnErasureLeavesOthersAndLaterEntriesAlone` (phpunit); backend behaviour with no browser surface

#### Scenario: A send after the erasure is logged as before

- **GIVEN** contact `c-1` was erased and `jan@example.nl` stays opted out
- **WHEN** a case update to `jan@example.nl` is refused
- **THEN** a new `suppressed` entry is appended as usual
- @e2e exclude covered by `tests/Unit/Outbound/Identity/OptOutRegistryTest.php::testAnErasureLeavesOthersAndLaterEntriesAlone` (phpunit); backend behaviour with no browser surface
