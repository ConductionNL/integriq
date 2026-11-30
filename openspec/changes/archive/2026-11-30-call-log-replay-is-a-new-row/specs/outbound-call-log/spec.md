# outbound-call-log (delta)

## MODIFIED Requirements

### Requirement: A failed call is replayed from the screen, singly and in bulk (REQ-OCD-002)

An administrator holding the replay permission MUST be able to replay a
failed call from its record, and to select several and replay them together
with a per-item outcome. The replay MUST use the audited act of
`dead-letter-replay` REQ-DLR-003 and the original dispatch path of
`execution-trace` REQ-006. The call log is append-only: a replay MUST be
recorded as a new call_log row whose `replayOf` names the call it replays,
carrying the replay's own attempt, response and outcome, and MUST NOT change
the row it replays. A dispatch that never reached the partner MUST be recorded
the same way. The replay's answer MUST name the new row.

#### Scenario: a notification lost during an outage is sent after the receiver returns
- GIVEN a ZGW Notificaties delivery that failed while the receiver was down
- WHEN an administrator replays it
- THEN a new row linked by `replayOf` records the replay's request, response and outcome, and the original row with its failed attempt is unchanged
- e2e: `tests/e2e/outbound-call-log.spec.ts`

#### Scenario: a replayed delivery is signed like a first one
- GIVEN a subscription holding a signing secret
- WHEN a failed delivery is replayed
- THEN the replayed request carries a valid signature under the subscription's current secret
- @e2e exclude signature verification; covered by PHPUnit against `webhook-signing` REQ-WHS-001

#### Scenario: a dry run changes nothing
- GIVEN a failed call
- WHEN an administrator runs the dry run
- THEN the request that would be sent is shown and no call is made and no record is written
- e2e: `tests/e2e/outbound-call-log.spec.ts`

### Requirement: The retry schedule is configuration, per connection (REQ-OCD-004)

The number of retries, the interval and the backoff MUST be configuration on
a connection, with an instance default. Changing them MUST NOT require a
release. A call that exhausts its retries MUST land in the dead-letter list
of `dead-letter-replay` rather than disappearing. The policy in force MUST be
recorded on the call. A call's attempts are its own row's attempts plus its
replay rows; when a replay uses up the policy, the dead-letter entry MUST be
written before the replay's row, and that row MUST carry `deadLettered` and
`deadLetterRef`. A call that already has a dead-lettered row MUST NOT be
dead-lettered again.

#### Scenario: a Digikoppeling connection gets its own schedule
- GIVEN a connection whose partner asks for six attempts over a day
- WHEN an administrator sets the policy and a call fails
- THEN the attempts follow that schedule and the record names the policy that governed them
- e2e: `tests/e2e/outbound-call-retry-policy.spec.ts`

#### Scenario: an exhausted call is dead-lettered, not lost
- GIVEN a call that exhausts its configured retries
- WHEN the last attempt fails
- THEN the call appears in the dead-letter list and stays replayable
- @e2e exclude the dead-letter hand-off; covered by PHPUnit `CallReplayServiceTest::testAnExhaustedCallIsDeadLetteredNotLost`

### Requirement: A replay names the mapping version it ran under (REQ-OCD-005)

A call record MUST name the mapping and its version at the time of the call.
A replay MUST offer the original version and the current one, MUST state
which it used, and MUST NOT silently switch. Editing a mapping MUST create a
new version rather than mutating the one past calls ran under.

#### Scenario: a mapping changed between the failure and the replay
- GIVEN a call recorded under mapping version 3 and a mapping now at version 4
- WHEN an administrator replays it
- THEN both versions are offered, the chosen one is recorded on the replay's row, and neither is applied silently
- e2e: `tests/e2e/outbound-call-log.spec.ts`

#### Scenario: an edit versions rather than mutates
- GIVEN a mapping past calls ran under
- WHEN an administrator edits it in the mapping editor
- THEN a new version is created and the recorded calls still name the version they ran under
- @e2e exclude version creation; covered by PHPUnit on the mapping service

### Requirement: Captured bodies age out and the record stays (REQ-OCD-009)

A record written during a window MUST carry `bodyExpiresAt`, the window end plus
the body retention (default 7 days, setting `call_log_body_retention_days`).
The cleanup job MUST remove the request and response bodies, and
`replayRequest`, from every record past its `bodyExpiresAt`, set
`bodyCaptured` to false and `bodyExpiredAt` to the time it ran, and keep the
rest of the record until its own retention ends. A failed call MUST keep the
request it sent as `replayRequest` so REQ-OCD-002 can replay it. `replayRequest`
MUST be readable only with the replay permission, MUST NOT appear in the call
log detail outside a window, and MUST be removed when the record's error
retention ends. A replay's row is written like any call: a failed replay keeps
the request it sent as `replayRequest`, and a successful one carries none.

#### Scenario: bodies captured last week are gone, the record is not
- GIVEN a record captured during a window, whose `bodyExpiresAt` passed yesterday
- WHEN the cleanup job runs
- THEN the record still shows the status, timing and headers, and no body
- @e2e exclude a background job; covered by PHPUnit `LogCleanUpTaskTest::testExpiredBodiesAreStrippedAndTheRecordKept`

#### Scenario: a failed delivery can still be replayed
- GIVEN a failed call outside any window
- WHEN an administrator with the replay permission replays it
- THEN the original request is sent again, and after the replay succeeds its row holds no `replayRequest`
- @e2e exclude a replay payload lifecycle; covered by PHPUnit `CallReplayServiceTest::testASuccessfulReplayRowCarriesNoReplayRequest`
