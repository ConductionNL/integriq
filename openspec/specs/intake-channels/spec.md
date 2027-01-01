# intake-channels Specification

## Purpose
Integriq turns a channel into a declared adapter with a routing rule, so a
message that is not an e-mail can open a case without a release. The contract
itself (REQ-IC-001..REQ-IC-005, REQ-IC-021) came with `intake-channels-beyond-mail`;
the Microsoft Teams adapter that builds on it (REQ-IC-006) came with
`teams-messages-open-cases`.

## Requirements

### Requirement: A Teams message arrives as an intake channel (REQ-IC-006)

Integriq MUST ship a `teams` adapter implementing `IntakeChannelAdapter`.
`receive()` MUST normalise a Microsoft Teams activity into the inbound shape:
the author as the correspondent, the message text stripped of its markup, the
attachments the activity carries, the conversation and message identifiers,
and the raw payload kept whole. `describe()` MUST say the channel can reply.
`reply()` MUST answer in the conversation the message came from, not by any
other route.

The adapter MUST NOT decide what a case is, MUST NOT name a case type, and
MUST NOT write in a consuming app. A Teams message MUST go through the same
routing rules, the same review inbox and the same case-number detection as
every other channel.

#### Scenario: A message naming a case number links to it

- GIVEN a routing rule for the `teams` channel and a message whose text names an existing case number
- WHEN the message arrives on the inbound endpoint
- THEN it is normalised, the reference is detected, and the owning app is offered the link
- @e2e exclude covered by `tests/Unit/Intake/TeamsIntakeRoutingTest.php::testAMessageNamingACaseNumberOffersTheLink` (phpunit); the real Teams adapter and router (`receive` then `routeOnce`, as the inbound endpoint calls them): the offered message is normalised (mention markup gone, entities decoded), carries caseReference ZAAK-2026-0042, and the rule maps it onto the owning app's payload; the message is stored routed

#### Scenario: A message naming nothing is offered as a new case

- GIVEN a routing rule mapping the `teams` channel onto a case type
- WHEN a message naming no case number arrives
- THEN the owning app is offered the message as the start of a case, with the author as correspondent
- @e2e exclude covered by `tests/Unit/Intake/TeamsIntakeRoutingTest.php::testAMessageNamingNothingIsOfferedAsANewCase` (phpunit); the offer to the owning app carries the text, an empty case reference and the Teams author as correspondent

#### Scenario: A message matching no rule is held with its reason

- GIVEN a Teams message that matches no routing rule
- WHEN it arrives
- THEN it is held in the review inbox with the reason, no case is opened, and nothing is dropped
- @e2e exclude covered by `tests/Unit/Intake/IntakeRoutingServiceTest.php::testAnUnroutableMessageIsHeldNotLost` (phpunit); the held row keeps the reason and no case event is dispatched

#### Scenario: The answer goes back into the thread

- GIVEN a case opened from a Teams message
- WHEN the owning app answers with a case number
- THEN the reply is posted into the same Teams conversation
- AND a channel that refuses the post reports the refusal rather than reporting success
- @e2e exclude an outbound post to a third party; covered by PHPUnit in mock mode

### Requirement: A channel acts as its connection's account (REQ-IC-020)

`POST /api/intake/channels/{channel}/inbound and POST /api/verdicts/inbound` MUST authenticate a delivery against the `intake-channel-<channelId> (verdicts: intake-channel-verdicts)` consumer, as REQ-CM-020 of `consumer-management` describes, and MUST run every OpenRegister write as that consumer's account. A bad signature MUST answer 401. A missing connection, account or right MUST answer 503 and write nothing. A write OpenRegister refuses MUST answer 503, never 200. Ruben approved this model on 2026-10-04.

#### Scenario: A signed delivery without a session is stored as the channel's account

- GIVEN an `intake-channel-form-submission` consumer whose account may create `intake_message`
- WHEN a correctly signed form submission arrives without a session
- THEN the answer is 202
- AND the intake message is written by that account
- @e2e exclude covered by `tests/Unit/Controller/IntakeWebhooksConsumerTest.php::testASignedFormSubmissionIsStoredAsTheConnectionsAccount` (phpunit); backend behaviour with no browser surface

#### Scenario: An account without the create right answers 503

- GIVEN an `intake-channel-verdicts` consumer whose account may not create `verdict`
- WHEN a correctly signed verdict arrives
- THEN the answer is 503 `intakeverdicts_account_lacks_rights` and nothing is written
- @e2e exclude covered by `tests/Unit/Controller/IntakeWebhooksConsumerTest.php::testAVerdictAccountWithoutCreateAnswers503` (phpunit); backend behaviour with no browser surface

#### Scenario: Each channel has its own connection

- GIVEN only an `intake-channel-verdicts` consumer
- WHEN a correctly signed delivery arrives on the form-submission channel
- THEN the answer is 503 `intakeformsubmission_connection_not_configured`
- @e2e exclude covered by `tests/Unit/Controller/IntakeWebhooksConsumerTest.php::testEachChannelHasItsOwnConnection` (phpunit); backend behaviour with no browser surface

#### Scenario: A wrong signature answers 401

- GIVEN an `intake-channel-form-submission` consumer
- WHEN a delivery arrives signed with another secret
- THEN the answer is 401 and nothing is stored
- @e2e exclude covered by `tests/Unit/Controller/IntakeWebhooksConsumerTest.php::testAWrongSignatureAnswers401` (phpunit); backend behaviour with no browser surface

### Requirement: A channel is a declared adapter behind one contract (REQ-IC-001)

Integriq MUST offer an `IntakeChannelAdapter` contract with `receive()`,
`describe()` and `reply()`, discovered through a DI tag and keyed by channel
id, with the same collision policy as the integration registry. An adapter
MUST normalise its payload into one inbound shape carrying the channel id,
the correspondent, the text, the attachments and the raw payload. A consumer
MUST NOT contain channel-specific code.

#### Scenario: a new channel arrives as an adapter, not a release of the consumer
- GIVEN a registered channel adapter for a messaging service
- WHEN a message arrives
- THEN it is normalised into the inbound shape and handed on, and no consuming app changed
- @e2e exclude covered by `tests/Unit/Intake/IntakeRoutingServiceTest.php::testANewChannelArrivesAsAnAdapter` (phpunit); an adapter the app has never seen is registered, its payload is normalised into an InboundMessage, and a rule routes it to a case type, with no other class involved

#### Scenario: describe says what a channel can do
- GIVEN a channel that cannot send a reply
- WHEN `describe()` is read
- THEN it says so, and the reply path reports `unsupported by this channel` rather than failing at send time
- @e2e exclude covered by `tests/Unit/Intake/IntakeChannelRegistryTest.php::testDescribeSaysWhetherAChannelCanReply`, `tests/Unit/Intake/IntakeChannelRegistryTest.php::testAChannelThatCannotReplySaysSo` and `tests/Unit/Intake/IntakeRoutingServiceTest.php::testAReplyOnAOneWayChannelIsUnsupported` (phpunit); describeAll() gives canReply false for one-way channels, and a reply there is STATUS_UNSUPPORTED, not sent and recorded as such

#### Scenario: an unknown channel id fails loudly
- GIVEN an inbound payload naming a channel no adapter answers to
- WHEN it is processed
- THEN it fails naming the channel id and nothing is created
- @e2e exclude covered by `tests/Unit/Intake/IntakeChannelRegistryTest.php::testAnUnknownChannelIdFailsLoudly` (phpunit); backend behaviour with no browser surface

### Requirement: A routing rule maps a channel and a payload onto a case type (REQ-IC-002)

Routing MUST be configuration: a rule names a channel, an optional condition
over the normalised payload, and the target the message opens. A message
matching no rule MUST be held in a reviewable inbox with its reason and MUST
NOT be dropped and MUST NOT open a default case. Changing a rule MUST NOT
require a release.

#### Scenario: two channels land on two different case types
- GIVEN a rule sending public space reports to `melding openbare ruimte` and another sending messaging traffic to `algemene vraag`
- WHEN one message arrives on each channel
- THEN each opens the target its rule names
- e2e: `tests/e2e/intake-channels.spec.ts`
- @e2e exclude covered by `tests/Unit/Intake/IntakeRoutingServiceTest.php::testTwoChannelsLandOnTwoDifferentCaseTypes` (phpunit); backend behaviour with no browser surface

#### Scenario: an unroutable message is held, not lost
- GIVEN a message matching no rule
- WHEN it is processed
- THEN it appears in the reviewable inbox with the reason, and no case is created
- e2e: `tests/e2e/intake-channels.spec.ts`
- @e2e exclude covered by `tests/Unit/Intake/IntakeRoutingServiceTest.php::testAnUnroutableMessageIsHeldNotLost` (phpunit); backend behaviour with no browser surface

#### Scenario: one bad message does not stop the channel
- GIVEN a batch of messages, one of which cannot be parsed
- WHEN the channel processes them
- THEN the rest are routed and the bad one is captured with its reason
- @e2e exclude covered by `tests/Unit/Intake/IntakeRoutingServiceTest.php::testOneBadMessageDoesNotStopTheChannel` (phpunit); backend behaviour with no browser surface

### Requirement: A submission arrives over a signed webhook and maps to a case type (REQ-IC-003)

Integriq MUST accept a form submission posted as an object to a signed public
endpoint, verify the signature before reading the body, and route it through
REQ-IC-002. The mapping from submission fields onto the target's fields MUST
be configuration. An unsigned or wrongly signed submission MUST be rejected
before any read and MUST be recorded as rejected.

#### Scenario: an Open Formulieren submission becomes a case without code
- GIVEN a configured submission mapping for a form
- WHEN a correctly signed submission arrives
- THEN a case of the mapped type exists with the mapped field values
- @e2e exclude a signed external post; covered by Newman against the endpoint

#### Scenario: a submission for a form nobody mapped is held, not guessed
- GIVEN a correctly signed submission for a form that no submission mapping or routing rule covers
- WHEN it arrives
- THEN it is held in the reviewable inbox with its reason, no case is written, and it can be routed again once a mapping exists
- @e2e exclude a signed external post; covered by PHPUnit on the routing service

#### Scenario: an unsigned submission is refused before it is read
- GIVEN a submission with no valid signature
- WHEN it arrives
- THEN it is rejected before the body is read, and the rejection is recorded
- @e2e exclude covered by `tests/Unit/Controller/IntakeChannelsControllerTest.php::testAnUnsignedDeliveryIsRefusedBeforeTheBodyIsRead` (phpunit); backend behaviour with no browser surface

#### Scenario: a mapping onto a field that does not exist fails at configuration time
- GIVEN a mapping naming a target field the case type does not have
- WHEN the administrator saves it
- THEN the save is refused naming the field
- @e2e exclude covered by `tests/Unit/Intake/IntakeRoutingServiceTest.php::testAMappingOntoAMissingFieldIsRefusedAtSave` (phpunit); the refusal names the field
- e2e: `tests/e2e/intake-channels.spec.ts`

### Requirement: A public space report carries its location and its media (REQ-IC-004)

The normalised inbound shape MUST carry an optional location and an ordered
list of media, and a channel that supplies them MUST populate both. A report
routed to a case type MUST write the location onto the target's declared
location field when one is mapped, and MUST hold the media as attachments
rather than as text.

#### Scenario: a streetlight report arrives with its coordinates and its photo
- GIVEN a public space report channel and a rule onto `melding openbare ruimte`
- WHEN a report with coordinates and two photos arrives
- THEN the case carries the location in its mapped field and both photos as attachments
- @e2e exclude an external report channel; covered by PHPUnit against a mock-mode fixture

#### Scenario: a channel without location says nothing rather than zero
- GIVEN a channel that supplies no location
- WHEN a message is routed
- THEN the location field is left unwritten, and no coordinate is invented
- @e2e exclude covered by `tests/Unit/Intake/IntakeChannelRegistryTest.php::testAReportWithoutCoordinatesGetsNoLocation` (phpunit); backend behaviour with no browser surface

### Requirement: A reply goes back over the channel it arrived on (REQ-IC-005)

An inbound message MUST record its channel id and its correspondent, and a
reply to it MUST be sent through that channel's `reply()`. A channel that
cannot reply MUST report `unsupported by this channel` and MUST NOT silently
fall back to another channel. Every reply MUST be recorded by the outbound
message log.

#### Scenario: a WhatsApp message is answered on WhatsApp
- GIVEN a case opened from a messaging channel
- WHEN a handler replies from the case
- THEN the reply leaves over the same channel to the same correspondent and is recorded
- @e2e exclude an external messaging channel; covered by PHPUnit against a mock-mode fixture

#### Scenario: no silent fallback to mail
- GIVEN a channel that cannot reply
- WHEN a handler attempts a reply
- THEN the attempt reports `unsupported by this channel` and nothing is sent over another channel
- e2e: `tests/e2e/intake-channels.spec.ts`
- @e2e exclude covered by `tests/Unit/Intake/IntakeChannelRegistryTest.php::testAChannelThatCannotReplySaysSo` (phpunit); backend behaviour with no browser surface

### Requirement: A handler works a message from the shared inbox (REQ-IC-021)

The intake inbox page MUST offer two row actions to a handler with the `intake.assign` or `intake.reply` action right. Assign MUST link a held or routed message to a case the handler picks, with its attachments, and MUST record who assigned it. Reply MUST send the handler's text through REQ-IC-005 on the channel the message arrived on. A handler without the right MUST NOT see the action.

#### Scenario: a handler assigns a held message to a case
@e2e tests/e2e/intake-channels.spec.ts
- GIVEN a Teams message held because no routing rule matched
- WHEN a handler picks "Toewijzen aan zaak" on its row and chooses a case
- THEN the message and its attachments are linked to that case
- AND the row shows the case and who assigned it
- e2e: `tests/e2e/intake-channels.spec.ts`

#### Scenario: a handler answers from the inbox
@e2e tests/e2e/intake-channels.spec.ts
- GIVEN a WhatsApp message in the inbox
- WHEN a handler picks "Beantwoorden" and sends a short text
- THEN the reply leaves over WhatsApp to the same correspondent and is recorded
- e2e: `tests/e2e/intake-channels.spec.ts`

#### Scenario: a reader without the right sees no actions
@e2e tests/e2e/intake-channels.spec.ts
- GIVEN a user who may read the inbox but has neither action right
- WHEN they open the inbox
- THEN no assign or reply action is shown
- e2e: `tests/e2e/intake-channels.spec.ts`

### Requirement: Routing rules are read as administrator configuration (REQ-IC-007)

The routing of an intake message MUST read the routing rules as the engine, with RBAC and multitenancy off, so that a message arriving on a non-administrator intake account is matched against every enabled rule. That read MUST be a read only. Creating, changing and deleting a rule MUST stay an administrator action, and an ordinary account MUST NOT be able to read a rule. Approved by Ruben on 2026-10-05.

#### Scenario: An enabled rule routes a message from the intake account

- **GIVEN** an enabled rule for the form-submission channel and an app that opens its target
- **WHEN** a signed submission arrives on the connection's ordinary intake account
- **THEN** the message is routed, not held
- @e2e exclude covered by `tests/Unit/Intake/IntakeRoutingServiceTest.php::testAnEnabledRuleRoutesWhenTheCallerCannotReadRules` (phpunit); with a caller that cannot read the deny-all rules (the ordinary intake account), the enabled rule is read with RBAC off and the message is routed

#### Scenario: Without an enabled rule the message is held

- **GIVEN** the rule is disabled or deleted
- **WHEN** a signed submission arrives
- **THEN** the message is held with "No routing rule matched"
- @e2e exclude covered by `tests/Unit/Intake/IntakeRoutingServiceTest.php::testAnUnroutableMessageIsHeldNotLost` (phpunit); with no rule the message is stored held with 'No routing rule matched channel "messaging"' and no case event is dispatched

#### Scenario: An ordinary account still cannot touch the rules

- **GIVEN** an account that is not an administrator, the intake account included
- **WHEN** it lists, reads, creates, updates or deletes a rule
- **THEN** it sees none and every write is refused
- @e2e exclude covered by `tests/Unit/Controller/IntakeChannelsControllerTest.php::testAnOrdinaryAccountCannotSaveARule` (phpunit); backend behaviour with no browser surface

### Requirement: A delivery is routed once (REQ-IC-022)

The public inbound endpoint MUST route a delivery once per channel and channel
message id. A delivery whose channel and `externalId` match a message stored
earlier as `routed` or `held` MUST be answered with that message and MUST NOT
be routed again, store a second message, or offer the owning app a second
case. A delivery without an `externalId`, or whose earlier message did not
finish routing (`received`, `failed`), MUST be routed as a new message. The
stored messages are the record of what was seen; no separate store is kept.

#### Scenario: A replayed Teams delivery opens no second case

- GIVEN a signed Teams delivery that was routed and opened a case
- WHEN the same signed request is delivered again
- THEN the answer carries the first message's id, status and target
- AND no second message is stored and no app is offered the message again
- @e2e exclude a signed third-party replay; covered by PHPUnit on the routing service and the controller

#### Scenario: The same id on another channel is another message

- GIVEN a message routed on the `teams` channel with id `a1`
- WHEN a message with id `a1` arrives on the `messaging` channel
- THEN it is routed as a new message
- @e2e exclude covered by `tests/Unit/Intake/IntakeRouteOnceTest.php::testEverythingElseIsRoutedAsNew` (phpunit); backend behaviour with no browser surface

### Requirement: A routing rule can hand its target a fixed value (REQ-IC-023)

A routing rule's `fieldMapping` source MAY be a fixed value,
`{"type": "const", "value": <text, number or true/false>}`, the shape Open
Formulieren mappings use for a constant. The value MUST reach the target
payload as written, and the message MUST NOT be able to change it. A source
object of any other shape MUST be refused when the rule is saved, naming the
field, and MUST write nothing at run time. The rule dialog MUST keep a fixed
value it does not edit when the rule is saved again.

Why: dossiq opens a case only when the payload names a case type id on
`caseType`, and no message carries one. Before this a rule could only map
message fields, so no channel message could open a dossiq case.

#### Scenario: A Teams rule opens a case of the case type it names

- GIVEN a rule on `teams` onto `case` with `caseType` as a fixed case type id and `title` from `text`
- WHEN a signed Teams message arrives
- THEN dossiq opens one case of that case type, titled with the message text
- AND the message is marked routed with the case as its target
- @e2e exclude a signed third-party delivery; covered by PHPUnit and the live check in tasks 2.2

#### Scenario: A malformed fixed value is refused at save

- GIVEN a rule whose `caseType` source is `{"value": "..."}` without `"type": "const"`
- WHEN the administrator saves it
- THEN the save answers 400 naming `caseType` and nothing is stored
- @e2e exclude covered by `tests/Unit/Intake/IntakeRoutingServiceTest.php::testAMalformedFixedValueIsRefusedAtSave` and `tests/Unit/Controller/IntakeChannelsControllerTest.php::testARuleWithABadMappingIsRefusedAtSave` (phpunit); a {value} without type const makes validateRule() refuse naming "caseType", and saveRule() answers a refused rule with 400 naming the field and stores nothing

### Requirement: A Word or Excel user sends the open document to intake from a task pane (REQ-ODI-001)

Integriq MUST serve an Office add-in manifest for Word and Excel and a task
pane. The pane MUST read the whole open document and post it, with its title
and application, to `POST /api/office-intake/document` as the signed-in user.
Integriq MUST take the document in as an `office-document` intake message
whose text and `fields.title` are the title, whose `fields.host` is `word` or
`excel`, and whose one attachment is the document, and MUST route it through
the routing rules. A document no rule matches MUST be held in the intake
inbox with its file. The pane MUST tell the user whether the document opened
a case or waits in the inbox. A user without the `intake.document` action
MUST see why, not a bare error.

#### Scenario: a Word document becomes a case
- GIVEN a routing rule on channel `office-document` whose condition is `fields.title` contains "Aanvraag" and whose target is the permit case type
- WHEN a user sends the open Word document titled "Aanvraag dakkapel" from the pane
- THEN the message is routed, the case app opens a permit case for it, and the document is handed over with it
- @e2e exclude covered by `tests/Unit/Controller/OfficeAddinControllerTest.php::testASentDocumentIsRoutedAsAnOfficeDocumentMessage` (phpunit); a send from the pane is routed as an `office-document` message titled "Aanvraag dakkapel" with the document's bytes as its attachment, and the answer names the case it opened (`routed`, targetSchema `case`, targetRef); the pane reads that answer as "Opened a case" (`tests/vitest/officePane.spec.js`). Opening the case from the route is the routing engine's, covered by its own tests

#### Scenario: a document no rule matches waits in the inbox
- GIVEN no routing rule matches the document
- WHEN a user sends it from the pane
- THEN the message is held with its file and the pane says it waits in the intake inbox
- @e2e exclude covered by `tests/Unit/Controller/OfficeAddinControllerTest.php::testADocumentNoRuleMatchesSaysItIsHeld` (phpunit); with no rule matching the send answers 201 `held` with no target, and the pane shows "In the intake inbox" (`tests/vitest/officePane.spec.js::says the document waits in the inbox when no rule matched`)

#### Scenario: someone without the action is told why
- GIVEN a user who does not hold the `intake.document` action
- WHEN they send a document
- THEN nothing is routed and the pane says an administrator must grant it
- @e2e exclude covered by `tests/Unit/Controller/OfficeAddinControllerTest.php::testSomeoneWithoutTheActionIsRefusedAndNothingIsRouted` (phpunit); a caller without `intake.document` gets 403 and no message is routed, and the pane answers a 403 with "Ask an administrator" (`tests/vitest/officePane.spec.js::says why when the person may not send`)

#### Scenario: the manifest names this instance
@e2e tests/e2e/intake-routing-rules.spec.ts
- GIVEN an administrator on the integriq admin page
- WHEN they download the Word and Excel add-in manifest
- THEN it is a task pane add-in for Word and Excel whose source location is this instance's `/office/pane` route
- test: `tests/Unit/Controller/OfficeAddinControllerTest.php::testTheManifestIsATaskPaneForWordAndExcelOnThisInstance` (phpunit); the manifest is a TaskPaneApp on the Document and Workbook hosts and its SourceLocation is the instance's pane address
