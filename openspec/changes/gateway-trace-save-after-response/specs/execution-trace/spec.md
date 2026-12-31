## MODIFIED Requirements

### Requirement: Trace persistence as one execution_trace object per execution (REQ-004)

The system MUST persist the assembled `ExecutionTraceContext` as exactly one
`execution_trace` OpenRegister object (register/schema `openconnector` /
`execution_trace`, register.d fragment per `design.md` Decision 2) when the
execution completes — on success, on pipeline short-circuit (e.g. an `error`
rule or approval suspension), or on an uncaught exception (`rule-pipeline`
REQ-RULE-001's HTTP 500 path) — using the minted `traceId` as the object's
own id. Persistence MUST be a single create for every entry point EXCEPT the
approval-suspend/resume continuation (`EndpointService::resumeFromApproval()`),
where the system MUST update the SAME `execution_trace` object (matched by
`traceId`, carried in the rehydrated `ApprovalService::rehydrateFlowToken()`
context) to append the `after`-phase steps rather than create a second,
disconnected trace for the same logical execution.

A gateway call that ends in a final state (`success`, `failed` or
`short_circuited`) MUST NOT wait for that write: the system MUST queue it as a
background job that writes the same payload under the same `traceId`, and the
trace MUST exist after the next background-job run. The system MUST still
write the trace in the request when the trace is `running` (an approval
suspension), when it is the approval-resume continuation, or when its payload
does not fit in a background-job argument.

#### Scenario: a successful execution persists exactly one trace

- **GIVEN** a traced endpoint call that completes successfully
- **WHEN** the response is returned
- **THEN** exactly one save of the trace is queued with `status: 'success'`
  and every step recorded during the request, and nothing is written in the
  request
- **AND** after the background job has run, exactly one `execution_trace`
  object exists with that status and those steps
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceBookkeepingTest.php::testASuccessfulAnswerPersistsOneSuccessTraceWithItsSteps` and `tests/Unit/Service/ExecutionTraceServicePersistLaterTest.php::testAQueuedPayloadIsWrittenThenExported` (phpunit); finalizeTrace on a 200 answer queues the trace exactly once, as success, carrying its rule, mapping and call steps, and the job writes that payload under its traceId

#### Scenario: a gateway call does not wait for the trace save

- **GIVEN** an endpoint served by the gateway, with execution traces on
- **WHEN** a client calls it and the call ends in a final state
- **THEN** the save of the `execution_trace` object is queued as a background
  job and is not done in the request
- **AND** the OpenTelemetry export of the trace is queued only after the job
  has written it
- @e2e exclude covered by `tests/Unit/Service/ExecutionTraceServicePersistLaterTest.php::testAFinishedTraceIsQueuedNotWritten` and `tests/Unit/BackgroundJob/ExecutionTracePersistJobTest.php::testTheQueuedPayloadIsWritten` (phpunit); the timing is a release-run reading, not a browser behaviour

#### Scenario: a trace that cannot be queued is written in the request

- **GIVEN** a trace that is `running` (an approval suspension), or whose
  payload does not fit in a background-job argument, or a server without a
  job list
- **WHEN** the call ends
- **THEN** the trace is written in the request, as before
- @e2e exclude covered by `tests/Unit/Service/ExecutionTraceServicePersistLaterTest.php::testARunningTraceIsWrittenInTheRequest`, `::testATraceTooLargeForAJobIsWrittenInTheRequest` and `::testWithoutAJobListTheTraceIsWrittenInTheRequest` (phpunit)

#### Scenario: an approval-suspended execution's resume appends to the same trace

- **GIVEN** a `before`-phase `approval` rule suspends a traced execution
  (`approval-workflow` REQ-001), producing a trace with `status: 'running'`
  and the `before`-phase steps
- **WHEN** an approver later approves and `EndpointService::resumeFromApproval()`
  runs the remaining `after`-phase rules
- **THEN** the SAME `execution_trace` object (same `traceId`) is updated
  with the `after`-phase steps appended and `status` set to its final value,
  in the approver's request
- **AND** no second `execution_trace` object is created for this execution
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceBookkeepingTest.php::testAResumeAppendsToTheSuspendedTrace` and `tests/Unit/Service/ExecutionTraceServiceCoverageTest.php::testAResumeContinuationIsLoggedAndSavedUnderTheSameId` (phpunit); the resume is persisted with resume true, not queued

#### Scenario: an uncaught rule exception still produces a completed trace

- **GIVEN** a rule that throws during a traced execution
- **WHEN** the pipeline surfaces the HTTP 500 (`rule-pipeline` REQ-RULE-001)
- **THEN** the `execution_trace` is queued with `status: 'failed'` and an
  `error` object carrying the endpoint name, rule name, rule type, and error
  message, the same fields the failed rule's log line names
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceBookkeepingTest.php::testAThrowingRuleLeavesAFailedTraceWithItsError` (phpunit); the pipeline answers the 500 itself, so finalizeTrace() reads the error object from the failed rule's `error` step
