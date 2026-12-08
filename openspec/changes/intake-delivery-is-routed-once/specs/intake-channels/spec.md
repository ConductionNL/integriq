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
