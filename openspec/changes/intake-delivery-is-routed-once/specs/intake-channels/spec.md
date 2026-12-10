## ADDED Requirements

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
- @e2e exclude covered by PHPUnit on the routing service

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
- @e2e exclude covered by PHPUnit on the routing service and the live check in tasks 2.2
