# mail-intake Specification

## Purpose
Integriq pulls messages from shared mailboxes and imports `.eml` and `.msg`
files into one `message` object, detects a case reference, and offers each
message to the owning app through a typed event (ADR-041). The owning app
links or creates; integriq never names a case schema. Unassigned attachments
go to filinq's document intake inbox. Requested by the dossiq competitor
analysis, finding B04.

## Requirements

### Requirement: A mailbox is a source and a message is an object (REQ-MAIL-001)

Integriq MUST offer a `mailbox` source type with `protocol` (`imap`,
`graph`), `folder`, `sinceCursor` and `casePattern`, and a `message` schema
with `sourceId`, `messageId`, `from`, `to[]`, `subject`, `receivedAt`,
`bodyText`, sanitized `bodyHtml`, `attachments[]`, `detectedReference` and a
lifecycle `received`, `linked`, `caseCreated`, `unassigned`. A re-poll MUST
NOT create a second object for the same `messageId` on the same source.

#### Scenario: A poll is idempotent
- GIVEN a mailbox source in mock mode with three fixture messages
- WHEN the synchronization runs twice
- THEN three `message` objects exist, each once
- @e2e exclude synchronization runs as a background job; covered by PHPUnit on `MailboxSourceHandler`

#### Scenario: Mail arrives without anyone pressing poll
- GIVEN two enabled mailbox sources, one of which names a protocol integriq cannot use
- WHEN the mailbox poll job runs (every five minutes)
- THEN the usable mailbox's new messages become `message` objects, and the unusable one is logged and skipped without stopping the sweep
- @e2e exclude background job; covered by PHPUnit `MailboxPollJobTest`

### Requirement: .eml and .msg files import into the same message shape (REQ-MAIL-002)

`POST /api/mail-intake/import` MUST accept an `.eml` or `.msg` upload for a
mailbox source the user may write, parse it locally, and create one
`message` object with its attachments. A file that does not parse MUST be
stored as a single attachment on a `received` message with a warning, never
dropped.

#### Scenario: An operator imports a saved Outlook message
@e2e tests/e2e/mail-intake.spec.ts
- GIVEN a mailbox source and an `.msg` file with two attachments
- WHEN the operator imports it onto that source
- THEN one `message` with two attachments exists and the mail intake page shows it
- e2e: `tests/e2e/mail-intake.spec.ts`

### Requirement: A received message is offered to the owning app as a typed event (REQ-MAIL-003)

For every new `message`, integriq MUST run the source's `casePattern`, set
`detectedReference`, and dispatch `MessageReceivedEvent` with the message
and the reference and a result slot. A listener MUST be able to answer
`linked`, `created` or `declined` with an object reference. Integriq MUST
record the outcome on the message and MUST NOT contain any case schema name
or case creation logic.

#### Scenario: A message with a case number is linked by the owning app
- GIVEN a message whose subject contains `ZAAK-2026-0042` and a listener that links it
- WHEN the event is dispatched
- THEN the message is `linked` with the listener's object reference
- @e2e exclude cross-app typed event; covered by PHPUnit with a stub listener

#### Scenario: A message without a reference becomes a case
- GIVEN a message with no reference and a listener that creates a case for it
- WHEN the event is dispatched
- THEN the message is `caseCreated` with the new object reference
- @e2e exclude cross-app typed event; covered by PHPUnit with a stub listener

### Requirement: Unassigned attachments go to the document intake inbox (REQ-MAIL-004)

When no listener sets an outcome, integriq MUST mark the message
`unassigned` and dispatch one `IntakeDocumentReceivedEvent` per attachment
with channel `mail`, the sender and subject as metadata, and the message as
`sourceRef`. When that event has no listener the attachments MUST stay in
integriq's file store.

#### Scenario: Nobody claims the message
- GIVEN a message with one attachment and no listener on `MessageReceivedEvent`
- WHEN intake runs
- THEN the message is `unassigned` and one `IntakeDocumentReceivedEvent` carried the attachment
- @e2e exclude event hand-off; covered by PHPUnit with a recording dispatcher

### Requirement: A message is not readable by everyone who can log in (REQ-MAIL-010)

Integriq MUST declare an `authorization` block that denies reads by default on
every schema holding message content, routing configuration or recipient key
material. A schema MUST NOT rely on instance configuration to become private, because
OpenRegister's `enforce_default_closed` setting governs only `create`, `update`,
`delete` and `destroy` — never `read`.

The block MUST be declared as a non-empty object whose rule lists are empty. An
empty block (`{}`) is NOT equivalent and MUST NOT be used: it is indistinguishable
from an absent block and leaves the schema open.

Reads MUST remain available to administrators, and to the owner of an individual
object, both of which are evaluated before the declared rule lists.

#### Scenario: an ordinary account cannot read an intercepted message
- GIVEN an account that is not an administrator and owns no messages
- WHEN it reads `mail_message` over the generic object API
- THEN no message is returned
- @e2e exclude covered by `tests/Unit/Settings/MailSchemaLockdownTest.php::testEveryActionIsDeclaredAndGrantedToNobody` (phpunit; read is granted to nobody, so OpenRegister returns only what the admin and owner checks allow); backend behaviour with no browser surface

#### Scenario: an administrator can still read
- GIVEN an administrator
- WHEN it reads `mail_message`
- THEN messages are returned, because the admin check precedes the rule lists
- @e2e exclude the order of the checks (administrator and owner before the declared rule lists) is evaluated inside OpenRegister, not in this repository; this app's half, that every action is declared and read is granted to nobody so only those two checks can allow it, is asserted by `tests/Unit/Settings/MailSchemaLockdownTest.php::testEveryActionIsDeclaredAndGrantedToNobody` (phpunit); backend behaviour with no browser surface

#### Scenario: the declaration is a rule list, not an empty block
- GIVEN any schema this requirement covers
- WHEN its declared `authorization` block is inspected
- THEN the block is non-empty
- AND every rule list it declares is present and empty
- @e2e exclude covered by `tests/Unit/Settings/MailSchemaLockdownTest.php::testNoSchemaUsesAnEmptyBlockWhichWouldCloseNothing` and `tests/Unit/Settings/MailSchemaLockdownTest.php::testEveryActionIsDeclaredAndGrantedToNobody` (phpunit); backend behaviour with no browser surface

#### Scenario: a schema added later is not silently open
- GIVEN a schema holding message content added after this change
- WHEN it declares no `authorization` block
- THEN the omission is detectable rather than defaulting to readable
- @e2e exclude covered by `tests/Unit/Settings/SchemaAuthorizationRatchetTest.php::testNoNewSchemaShipsWorldReadable` (phpunit); backend behaviour with no browser surface

### Requirement: A mailbox's handler group reads that mailbox's mail (REQ-MAIL-011)

Ruben's decision on integriq#2105 (8 Dec 2026). A mailbox source MAY name a Nextcloud group in
`configuration.handlerGroup`. Integriq SHALL then grant that group `read` on the `mail_message`
objects whose `sourceId` is that source, through a rule `{"group": <handlerGroup>, "match":
{"sourceId": <source uuid>}}` on the `mail_message` schema, and on no other message. Create,
update and delete stay closed to everyone but administrators. A source without a handler group,
or naming OpenRegister's reserved `public` or `authenticated` group, adds no rule. The rules SHALL
be written again after every register import (which resets the block to REQ-MAIL-010's deny-all)
and after every save or delete of a mailbox source.

#### Scenario: the handler group reads its own mailbox
- GIVEN mailbox source `S` with `configuration.handlerGroup` `post-burgerzaken`
- WHEN a member of `post-burgerzaken` lists `mail_message`
- THEN the messages with `sourceId` `S` are returned, and no message of another mailbox
- @e2e exclude covered by `tests/Unit/Service/Mail/MailHandlerAccessTest.php::testHandlerGroupReadsOnlyItsOwnMailbox` (phpunit); backend behaviour with no browser surface

#### Scenario: a mailbox without a handler group stays administrator-only
- GIVEN a mailbox source without `handlerGroup`
- WHEN the rules are written
- THEN no read rule names that source
- @e2e exclude covered by `tests/Unit/Service/Mail/MailHandlerAccessTest.php::testNoGroupOrReservedGroupAddsNoRule` (phpunit); backend behaviour with no browser surface

#### Scenario: an import does not take the access away
- GIVEN a mailbox source with a handler group
- WHEN the register is imported again on upgrade
- THEN the repair step ApplyMailHandlerAccess writes the source's read rule back
- @e2e exclude covered by `tests/Unit/Repair/ApplyMailHandlerAccessTest.php::testAppliedGroupsAreReported` and `tests/Unit/Service/Mail/MailHandlerAccessTest.php::testApplyWritesTheRulesOntoTheSchema` (phpunit); backend behaviour with no browser surface
