# outbound-call-log Specification

## Purpose
Integriq records every call it makes to an external system with its request
and its response, lets an administrator replay a failed one, and takes its
retry schedule from configuration rather than from a constant. Round 4
discovery cluster 27, candidates C-integrations-7 (matrix hole),
C-integrations-31 (matrix hole), C-integrations-45 (matrix hole),
C-integrations-12, 6, 16, 20 and 32, row 6.11, number 8 of the twenty-five
loudest.

## Requirements

### Requirement: Every outbound call is a record with its request and its response (REQ-OCD-001)

Integriq MUST write a call record for every outbound call, carrying the
target, the trace id from `execution-trace` REQ-001, the method, the URL
without secrets, the redacted request and response headers, the status, the
size and the duration. The request body and the response body MUST be stored
only when the call's source had an open investigation window at the moment of
the call (REQ-OCD-008), or when the calling code passed `logBody` and is on
the allowlist of REQ-OCD-010. Outside those cases neither body is stored, for
a success or a failure. Secrets MUST be redacted before the record is
written. The log MUST filter by target, status and time, and MUST be readable
only to a principal holding a named permission.

#### Scenario: a failed StUF call is found without a container log
@e2e tests/e2e/outbound-call-log.spec.ts
- GIVEN a StUF call that returned a fault while its source had an open investigation window
- WHEN an administrator filters the call log by failed status
- THEN the call is listed, and opening it shows the request sent and the fault returned
- e2e: `tests/e2e/outbound-call-log.spec.ts`

#### Scenario: a failure outside a window keeps no body
@e2e tests/e2e/call-log-no-window-no-body.spec.ts
- GIVEN a source without an open window
- WHEN a call to it returns 500 with a body
- THEN the record carries the status, the timing and the redacted headers, `bodyCaptured` is false, and neither the request body nor the response body is stored
- e2e: `tests/e2e/call-log-no-window-no-body.spec.ts`

#### Scenario: a credential never reaches the record
- GIVEN a call whose headers carry an authorization token
- WHEN the record is written
- THEN the token is redacted before the write
- @e2e exclude covered by `tests/Unit/Outbound/CallReplayServiceTest.php::testACredentialIsRedactedBeforeTheWrite` (phpunit); backend behaviour with no browser surface

#### Scenario: the log is permissioned
- GIVEN a principal without the call-log permission
- WHEN they request the log
- THEN the request is refused and no call is disclosed
- @e2e exclude covered by `tests/Unit/Controller/CallLogControllerReplayTest.php::testWithoutTheReadPermissionNoCallIsDisclosed` (phpunit); backend behaviour with no browser surface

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
- @e2e exclude covered by `tests/Unit/Outbound/CallReplayServiceTest.php::testAReplayIsANewRowAndNeverTouchesTheCall` (phpunit); the replay is a new row with replayOf, its own attempt, outcome and status code, and the failed call is byte-for-byte unchanged

#### Scenario: a replayed delivery is signed like a first one
- GIVEN a subscription holding a signing secret
- WHEN a failed delivery is replayed
- THEN the replayed request carries a valid signature under the subscription's current secret
- @e2e exclude covered by `tests/Unit/Service/EventServiceTest.php::testAReplayedDeliveryIsSignedLikeAFirstOne` (phpunit); replayMessage() of a failed push message re-delivers once, and the POST's X-OpenConnector-Signature (t=..,v1=..) verifies as HMAC-SHA256 of t.body under the subscription's current signingSecret

#### Scenario: a dry run changes nothing
@e2e tests/e2e/outbound-call-log.spec.ts
- GIVEN a failed call
- WHEN an administrator runs the dry run
- THEN the request that would be sent is shown and no call is made and no record is written
- e2e: `tests/e2e/outbound-call-log.spec.ts`

### Requirement: A call can be fired by hand (REQ-OCD-003)

An administrator holding the replay permission MUST be able to fire a call
for a chosen subscription or target without waiting for the event that would
have triggered it. A hand-fired call MUST be recorded as such, naming the
principal who fired it, and MUST be indistinguishable to the receiver from a
triggered one.

#### Scenario: a partner asks for a message to be sent again today
- GIVEN a subscription and a chosen object
- WHEN an administrator fires the delivery by hand
- THEN the receiver gets the same shape it would have got, and the record names the principal who fired it
- e2e: `tests/e2e/outbound-call-log.spec.ts`
- @e2e exclude covered by `tests/Unit/Outbound/CallReplayServiceTest.php::testFiringByHandRecordsThePrincipal` (phpunit); a hand-fired call sends the receiver the exact request a triggered call would have sent and the record names firedBy beheerder

#### Scenario: firing by hand needs the permission
- GIVEN a principal without the replay permission
- WHEN they attempt to fire a call
- THEN the attempt is refused and nothing is sent
- @e2e exclude covered by `tests/Unit/Controller/CallLogControllerReplayTest.php::testWithoutTheReplayPermissionNothingIsFired` (phpunit); backend behaviour with no browser surface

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
@e2e tests/e2e/outbound-call-retry-policy.spec.ts
- GIVEN a connection whose partner asks for six attempts over a day
- WHEN an administrator sets the policy and a call fails
- THEN the attempts follow that schedule and the record names the policy that governed them
- e2e: `tests/e2e/outbound-call-retry-policy.spec.ts`

#### Scenario: an exhausted call is dead-lettered, not lost
@e2e tests/e2e/call-dead-letter.spec.ts
- GIVEN a call that exhausts its configured retries
- WHEN the last attempt fails
- THEN the call appears in the dead-letter list and stays replayable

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
- @e2e exclude covered by `tests/Unit/Outbound/CallReplayServiceTest.php::testAReplayNamesTheMappingVersionItRanUnder` (phpunit); the preview offers recorded 3 and current 4, a replay naming no version keeps 3, a chosen 4 is recorded on the replay row and its attempt

#### Scenario: an edit versions rather than mutates
- GIVEN a mapping past calls ran under
- WHEN an administrator edits it in the mapping editor
- THEN a new version is created and the recorded calls still name the version they ran under

### Requirement: An external verdict is recorded against the record it judges (REQ-OCD-006)

Integriq MUST accept a verdict from an external checker for a named object,
carrying a state of `pass`, `fail` or `pending`, a source and a reason, and
MUST make it readable by the owning app. Integriq MUST NOT act on a verdict
and MUST NOT change the object it judges.

#### Scenario: a ketenpartner returns a machine verdict
- GIVEN an external checker posting a `fail` with a reason for a case
- WHEN the verdict arrives
- THEN it is stored against that case, readable by dossiq with its source and reason
- @e2e exclude covered by `tests/Unit/Outbound/CallReplayServiceTest.php::testAVerdictIsStoredAgainstItsObject` (phpunit); a fail verdict from ketenpartner is stored against zaak/1 and read back by forObject with its state, source and reason

#### Scenario: a verdict changes nothing by itself
- GIVEN a stored `fail` verdict
- WHEN the object is read
- THEN the object is unchanged and the verdict sits beside it
- @e2e exclude covered by `tests/Unit/Outbound/VerdictServiceTest.php::testAVerdictIsNormalisedAndStoredInTheRegister` (phpunit); recording a verdict makes exactly one save, into the verdict schema of the integriq register, naming the object by objectRef; the judged object itself is never written

### Requirement: A blocking pre-check asks an outside system and reports the answer (REQ-OCD-007)

Integriq MUST support a pre-check that calls a configured external system
before a declared act, waits for its answer within a configured timeout, and
reports `allow`, `refuse` or `no answer` to the caller with the reason given.
A timeout MUST report `no answer` and MUST NOT report `allow`. What a refusal
means to the caller's act is the caller's decision.

#### Scenario: an outside process refuses and the reason travels
- GIVEN a pre-check configured on an act and an external system answering `refuse` with a reason
- WHEN the pre-check runs
- THEN the caller receives `refuse` with that reason
- @e2e exclude an external decision endpoint; covered by PHPUnit against a mock-mode fixture

#### Scenario: a timeout is not permission
- GIVEN an external system that does not answer within the timeout
- WHEN the pre-check gives up
- THEN it reports `no answer`, never `allow`, and the attempt is recorded
- @e2e exclude a timeout path; covered by PHPUnit

### Requirement: An administrator opens a bounded investigation window per source (REQ-OCD-008)

An administrator MUST be able to open an investigation window on one source for
a number of hours between 1 and the instance maximum (default 72, setting
`call_log_body_capture_max_hours`), with a non-empty reason, and to close it
early. Opening MUST store `bodyCaptureUntil`, `bodyCaptureReason` and
`bodyCaptureBy` on the source. Opening and closing MUST each be recorded on the
source's audit trail with the principal and the reason. A request for more
hours than the maximum MUST be refused, not shortened. The window MUST close
by itself: a call made after `bodyCaptureUntil` stores no body, with no job or
person needed. A principal who only holds the call-log read permission MUST
NOT be able to open a window.

#### Scenario: an administrator investigates a partner for a day
@e2e tests/e2e/investigation-window-day.spec.ts
- GIVEN the source `zgw-zaken` without a window, and an administrator
- WHEN she opens a window of 24 hours with the reason "melding 4711: verkeerde zaaktypen"
- THEN calls to `zgw-zaken` in the next 24 hours store their request and response bodies, the record says `bodyCaptured: true`, and the source's audit trail names her and the reason

#### Scenario: the window switches itself off
- GIVEN a window on `zgw-zaken` that ended one minute ago
- WHEN integriq calls `zgw-zaken`
- THEN the record stores no body and says `bodyCaptured: false`
- @e2e exclude a time boundary; covered by PHPUnit `CallServiceBodyCaptureTest::testACallAfterTheWindowEndsStoresNoBody` with an injected clock

#### Scenario: a window longer than the maximum is refused
- GIVEN the instance maximum of 72 hours
- WHEN an administrator asks for 200 hours
- THEN the request is refused with the maximum in the message, and no window is opened
- @e2e exclude a server-side validation; covered by PHPUnit `BodyCaptureControllerTest::testMoreHoursThanTheMaximumIsRefused`

#### Scenario: a reader cannot open a window
- GIVEN a principal with only the call-log read permission
- WHEN they try to open a window
- THEN the request is refused with 403 and the source is unchanged
- @e2e exclude covered by `tests/Unit/Controller/BodyCaptureControllerTest.php::testAReaderCannotOpenAWindow` (phpunit); backend behaviour with no browser surface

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
@e2e tests/e2e/outbound-call-log.spec.ts
- GIVEN a failed call outside any window
- WHEN an administrator with the replay permission replays it
- THEN the original request is sent again, and after the replay succeeds its row holds no `replayRequest`

### Requirement: Call records are readable only by admins and through integriq's own endpoints (REQ-OCD-012)

The `call_log` schema MUST declare an `authorization` block that grants every
verb (create, read, update, delete) to the `admin` group only, so OpenRegister's
generic object API refuses call records to every other account. Integriq's own
code MUST read and write call records past that rule (`_rbac: false`) and gate
access itself: the call-log endpoints with the call-log read and replay
permissions, the engine because it records calls on behalf of whoever triggered
them. Decision 137 (Q-integriq-1): a failed call keeps the request it sent, and
the field rule of REQ-OCD-009 holds only when the generic API cannot read the row.

#### Scenario: a non-admin cannot read call records through the generic API
- GIVEN a signed-in account that is not in the admin group
- WHEN it lists `/apps/openregister/api/objects/integriq/call_log`, or opens one record by id
- THEN the list holds no call record and the single read is refused
- @e2e exclude an authorization refusal on another app's API; covered by PHPUnit `CallLogLockdownTest::testEveryVerbOnTheCallLogSchemaIsAdminOnly` and the Newman folder "12. Call log is admin-only"

#### Scenario: a call a non-admin triggers is still recorded
- GIVEN a non-admin whose action makes integriq call a source, or an inbound consumer call
- WHEN integriq records the call
- THEN the record is written, because integriq writes call records past the admin-only rule
- @e2e exclude covered by `tests/Unit/Outbound/CallRecorderRbacTest.php::testEveryCallLogAccessBypassesRbac` (phpunit); backend behaviour with no browser surface

#### Scenario: the call log pages keep working
- GIVEN a principal with the call-log read permission
- WHEN they open a call in integriq
- THEN CallLogController returns it, read through the recorder past the admin-only rule
- @e2e exclude covered by `tests/Unit/Controller/CallLogTenantScopingTest.php::testAReaderOpensACallOfTheirOwnOrganisation` (phpunit); show() answers 200 with the call, read by CallRecorder with _rbac off (past the admin-only call_log schema) and the organisation filter on

### Requirement: Personal data is masked before a body is logged (REQ-PDM-001)

Integriq MUST mask the values of declared personal data fields in every request and response body, header and URL it writes to the call log, to a trace snapshot or to an outbound message record, before the write. The declared list MUST cover at least BSN, name, address, date of birth, e-mail address and telephone number, in JSON and in XML bodies, and an administrator MUST be able to add field names. Masking MUST run in the same pass as the secret masking of REQ-006 and MUST NOT change the message that is sent.

#### Scenario: a StUF call with a BSN is logged without it
- GIVEN an outbound StUF-ZKN call whose body carries `inp.bsn` and `geslachtsnaam`
- WHEN the call log record is written
- THEN both values read `[afgeschermd]` in the stored request
- AND the partner received the real values
- @e2e exclude covered by `tests/Unit/Service/CallServicePersonalDataMaskingTest.php::testAStufCallIsLoggedWithoutItsBsnAndSurname` (phpunit); backend behaviour with no browser surface

#### Scenario: an administrator adds a field
@e2e tests/e2e/personal-data-field-added.spec.ts
- GIVEN an administrator who adds `kenteken` to the personal data list
- WHEN a call with a `kenteken` field is logged
- THEN its value is masked in the record

### Requirement: A caller can have a call recorded without any body (REQ-OCD-013)

The call engine SHALL accept a per-call option, `withholdBodies`, set by the calling code. A call
made with it SHALL be written to the call log as one record that names the source, the direction,
the status, the moment, and the Nextcloud user in whose session the call ran when there is one.
That record SHALL keep of the request only the method and the URL without query string or
fragment, and of the response only the status code, status message, response time, size and
encoding. It SHALL NOT hold a request body, a response body, request or response headers, query
parameters, a replay request or a body expiry, and `bodyCaptured` SHALL be false. The option SHALL
win over an open investigation window on the source and over `logBody` on the same call. No app
setting, source field or request configuration key SHALL switch the option off. A buffered record
and the execution trace step of the call SHALL follow the same rule. The caller SHALL still
receive the full response.

#### Scenario: A call inside an investigation window is recorded without bodies

- **GIVEN** a source with an open investigation window
- **WHEN** a call is made with `withholdBodies`
- **THEN** one call log record SHALL be written with the source, the status and the asking user
- **AND** the stored record, read as one string, SHALL hold no part of the request body or the response body
- @e2e exclude covered by `tests/Unit/Service/CallServiceWithheldBodiesTest.php::testAnAnsweredCallIsARecordWithoutBodiesEvenInsideAWindow` (phpunit); backend behaviour with no browser surface

#### Scenario: A failed call keeps no replay request

- **WHEN** a call made with `withholdBodies` is answered with an error status
- **THEN** the record SHALL hold no replay request and no body expiry
- @e2e exclude covered by `tests/Unit/Service/CallServiceWithheldBodiesTest.php::testAFailedCallKeepsNoReplayRequest` (phpunit); backend behaviour with no browser surface

#### Scenario: Another option cannot put the bodies back

- **WHEN** a call is made with `withholdBodies` and with `logBody`
- **THEN** the record SHALL hold no body
- @e2e exclude covered by `tests/Unit/Service/CallServiceWithheldBodiesTest.php::testTheSwitchWinsOverLogBody` (phpunit); backend behaviour with no browser surface

#### Scenario: A call without a user

- **WHEN** a call is made with `withholdBodies` outside a user session
- **THEN** the record SHALL be written without a user
- @e2e exclude covered by `tests/Unit/Service/CallServiceWithheldBodiesTest.php::testACallWithoutAUserRecordsNoUser` (phpunit); backend behaviour with no browser surface

### Requirement: Code may keep bodies only for listed public-data callers (REQ-OCD-010)

The per-call `logBody` option MUST be honoured only for callers on an allowlist
held in one constant. The allowlist MUST contain exactly the callers whose data
is public. On `development` at the time of writing that is
`OCA\Integriq\Adapters\Slo\SloCurriculumClientHttp`. A test MUST fail when a
class outside the allowlist passes `logBody`.

#### Scenario: a new caller cannot switch body logging on in code
- GIVEN a class outside the allowlist that passes `logBody: true`
- WHEN the test suite runs
- THEN `CallServiceBodyCaptureTest::testOnlyListedCallersPassLogBody` fails, naming the class
- @e2e exclude covered by `tests/Unit/Service/CallServiceBodyCaptureTest.php::testOnlyListedCallersPassLogBody` (phpunit); backend behaviour with no browser surface

### Requirement: The source page shows the window and says when no body was stored (REQ-OCD-011)

The source detail page SHALL let an administrator open an investigation window
(hours and a reason) through the endpoints of REQ-OCD-008, SHALL show
"Bodies are stored until {time}" while a window is open, and SHALL offer a
button that closes it early. The call log detail of a record that was not
captured SHALL say "No body stored: no investigation window was open". A user without the
administrator permission SHALL NOT see the open button.

#### Scenario: an administrator investigates a partner for a day from the page
@e2e tests/e2e/outbound-call-log.spec.ts
- GIVEN the source `zgw-zaken` without a window, and an administrator on its detail page
- WHEN she opens a window of 24 hours with the reason "melding 4711: verkeerde zaaktypen"
- THEN the page shows "Bodies are stored until" with the end time and a stop button, and a call made in that window shows its bodies in the call log detail
- e2e: `tests/e2e/outbound-call-log.spec.ts`

#### Scenario: a record without a window says why it has no body
@e2e tests/e2e/outbound-call-log.spec.ts
- GIVEN a call log record made while no window was open
- WHEN an administrator opens its detail
- THEN the detail says "No body stored: no investigation window was open"
- e2e: `tests/e2e/outbound-call-log.spec.ts`
