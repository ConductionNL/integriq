# exchange-jobs Specification

## Purpose
Integriq carries another app's data exchange jobs on its own schemas: the `job` row, its
`job_log`, a `mapping` row and, for a rejected record, a `sync_item_dead_letter` row. The
owning app keeps the domain decision of whether a job may run and which records may leave, and
answers integriq's gate for it. Decision D7 (learniq round 1, 2026-09-27) and ADR-041 (typed
events for cross-app commands, no server-side HTTP between apps). The full interface is
`openspec/changes/archive/2026-09-29-learniq-exchange-jobs-native/contract.md`.

## Requirements

### Requirement: REQ-001: An exchange job is a tagged native job
Integriq MUST store an exchange job as a `job` row whose `jobClass` is
`OCA\Integriq\Service\Job\ExchangeJobAction`, carrying `exchangeTarget`, `exchangeDirection`,
`ownerApp`, `ownerRef`, `exchangeScope`, `exchangeMapping` and `exchangeStatus`. It MUST accept
exactly the fourteen targets of the contract and only the directions the contract lists for
each target. A new exchange job MUST be enabled, single-run and `queued`, so the next scheduler
pass runs it once.

#### Scenario: an app asks integriq to carry a ROD export
- GIVEN integriq is installed
- WHEN learniq dispatches `ExchangeJobRequestedEvent` for target `bron-rod`, direction `export`
- THEN a `job` row exists with `jobClass` `OCA\Integriq\Service\Job\ExchangeJobAction`, `exchangeTarget` `bron-rod`, `ownerApp` `learniq`, `singleRun` true, `isEnabled` true and `exchangeStatus` `queued`
- AND the event's `getJobId()` returns that row's uuid
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobServiceTest.php::testAnAppAsksIntegriqToCarryARodExport` (phpunit); backend behaviour with no browser surface

#### Scenario: an unknown target is refused
- GIVEN integriq is installed
- WHEN an app dispatches `ExchangeJobRequestedEvent` for target `fax`
- THEN no job row is created
- AND the event carries the refusal code `target-unknown`
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobServiceTest.php::testAnUnknownTargetIsRefused` (phpunit); backend behaviour with no browser surface

#### Scenario: a direction the target does not support is refused
- GIVEN integriq is installed
- WHEN an app requests target `leerplicht` with direction `import`
- THEN the event carries the refusal code `direction-unsupported`
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobServiceTest.php::testADirectionTheTargetDoesNotSupportIsRefused` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-002: A migrated job keeps its history
When `ExchangeJobRequestedEvent` carries a `history` block, integriq MUST store the recorded
status, timestamps and result on the job, and one dead letter per recorded rejection whose status
is translated by the `learniq-exchange-rejection-status` mapping. A job whose history is finished
(`succeeded`, `partial`, `failed`, or `running` when it was cut off) MUST be created disabled so it
never runs. A job that was still waiting (`queued`, `pending-parent-review`) MUST be created
`queued` and enabled, so its gate decides again. A second request with the same
`history.legacyId` MUST return the existing job's id and create nothing.

#### Scenario: a finished learniq job is migrated
- GIVEN a learniq DataExchangeJob that succeeded with one rejection in status `waived`
- WHEN learniq's repair step dispatches the event with that history
- THEN a disabled `job` row exists with `exchangeStatus` `succeeded` and `migratedFrom` equal to the legacy id
- AND one `sync_item_dead_letter` row points at it with status `discarded`
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeRejectionServiceTest.php::testAFinishedLearniqJobIsMigratedWithItsRejection` (phpunit); the listener with the real job and rejection services on one store writes a disabled succeeded job with migratedFrom and one discarded dead letter whose exchangeJob is that job

#### Scenario: a job that was waiting for parent review is migrated
- GIVEN a learniq OSO job in `pending-parent-review`
- WHEN it is migrated
- THEN the job is enabled with `exchangeStatus` `queued`, so the next pass asks learniq's gate
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobServiceTest.php::testAJobThatWasWaitingForParentReviewIsMigratedQueued` (phpunit); backend behaviour with no browser surface

#### Scenario: the migration runs twice
- GIVEN a job was migrated from legacy id L
- WHEN the event is dispatched again with `history.legacyId` L
- THEN the event returns the first job's id and no new row is written
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobServiceTest.php::testTheMigrationRunsTwice` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-003: Integriq asks the owning app before a job runs, and fails closed
Before an exchange job runs, integriq MUST dispatch `ExchangeGateRequestedEvent` and MUST run
the job only when the owning app answered `allow`. It MUST refuse the run, record the refusal
as the job's `gateDecision` and set `exchangeStatus` to `refused` when the job names no owning
app, the owning app is not enabled, no listener answered, the listener threw, or the owning
app answered `refuse`. Integriq MUST NOT call the owning app over HTTP.

#### Scenario: the owning app allows the job
- GIVEN an exchange job owned by learniq and learniq answers `allow` with two records
- WHEN the scheduler runs the job
- THEN the job's `gateDecision.decision` is `allow`
- AND both records are handed to the target's handler
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobRunnerTest.php::testTheOwningAppAllowsTheJob` (phpunit); backend behaviour with no browser surface

#### Scenario: the owning app refuses
- GIVEN learniq answers `refuse` with code `teldatum-unconfirmed` and a reason
- WHEN the scheduler runs the job
- THEN no record reaches the handler
- AND `exchangeStatus` is `refused` and `gateDecision` holds that code and reason
- AND an `ExchangeJobConcludedEvent` with status `refused` is dispatched
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobRunnerTest.php::testTheOwningAppRefuses` (phpunit); backend behaviour with no browser surface

#### Scenario: the owning app is absent
- GIVEN the job's `ownerApp` is not enabled
- WHEN the scheduler runs the job
- THEN the job is refused with code `gate-app-absent` without dispatching the gate event
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeGateClientTest.php::testTheOwningAppIsAbsent` (phpunit); backend behaviour with no browser surface

#### Scenario: nobody answers the gate
- GIVEN the owning app is enabled but registers no gate listener
- WHEN the scheduler runs the job
- THEN the job is refused with code `gate-unanswered`
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeGateClientTest.php::testNobodyAnswersTheGate` (phpunit); backend behaviour with no browser surface

#### Scenario: the gate listener throws
- GIVEN the owning app's gate listener throws
- WHEN the scheduler runs the job
- THEN the job is refused with code `gate-error` and the exception does not escape the run
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeGateClientTest.php::testTheGateListenerThrows` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-004: The job's mapping transforms each allowed record
When a job names `exchangeMapping`, integriq MUST apply that `mapping` row to each allowed
record's `data` before the handler sees it. A record whose mapping throws MUST become a
rejection with code `mapping-failed` while the other records continue. A job that names a
mapping slug that does not exist MUST fail with `mapping-missing` before the gate is asked.

#### Scenario: a record is mapped onto the target's field names
- GIVEN the job names `learniq-bron-rod-export-learner` and a record with `givenName` "Sanne"
- WHEN the job runs
- THEN the handler receives the record with `voornamen` "Sanne"
- @e2e exclude covered by `tests/Unit/Service/Exchange/LearniqLearnerExportMappingTest.php::testARecordIsMappedOntoTheTargetsFieldNames` (phpunit); the shipped learniq-bron-rod-export-learner row, run through OpenRegister's mapping engine, turns givenName Sanne into voornamen Sanne (the runner hands the mapped data to the handler, ExchangeJobRunnerTest mapped-partial)

#### Scenario: the mapping slug does not exist
- GIVEN the job names the mapping slug `learniq-nonexistent`
- WHEN the job runs
- THEN `exchangeStatus` is `failed` with the message naming `mapping-missing`
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobRunnerTest.php::testTheMappingSlugDoesNotExist` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-005: Export handlers hand records to the existing adapters
For `bron-rod`, `leerplicht`, `oso` export, `swv`, `uwlr` export, `edu-v`, `basispoort` and
`entree-content`, integriq MUST hand each record to the matching adapter service with the
kenmerk `<jobId>:<recordId>`, taking target parameters from the record's data first and the
job's scope second. A record the adapter refuses MUST become a rejection
(`translation-failed` or `send-failed`) without stopping the others. Any other target and
direction MUST fail the job with `no-handler` without asking the gate.

#### Scenario: a ROD export sends one bericht per record
- GIVEN a `bron-rod` export job whose scope has `berichtsoort` `inschrijving` and two allowed records
- WHEN the job runs
- THEN `RodService::sendBericht()` is called twice with berichtsoort `inschrijving`
- AND the job's `exchangeResult` shows 2 processed and 2 accepted and `exchangeStatus` is `succeeded`
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeTargetDispatcherTest.php::testARodExportSendsOneBerichtPerRecord` (phpunit); backend behaviour with no browser surface

#### Scenario: one record fails translation
- GIVEN a `leerplicht` export job with two records, one missing its `bsn`
- WHEN the job runs
- THEN one melding is sent and one rejection with code `translation-failed` exists
- AND `exchangeStatus` is `partial`
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeTargetDispatcherTest.php::testOneRecordFailsTranslation` (phpunit); backend behaviour with no browser surface

#### Scenario: a target without an adapter
- GIVEN an exchange job for `surfconext`
- WHEN the job runs
- THEN `exchangeStatus` is `failed` with `no-handler` and no gate event is dispatched
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobRunnerTest.php::testATargetWithoutAnAdapter` (phpunit); backend behaviour with no browser surface

#### Scenario: an SWV hand-off without a receiver
- GIVEN an `swv` export job whose scope has no `receiverId`
- WHEN the job runs
- THEN `exchangeStatus` is `failed` with `source-missing`
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeTargetDispatcherTest.php::testAnSwvHandOffNeedsAReceiver` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-006: A rejected record is a dead letter with a correction loop
Integriq MUST store each rejected record as a `sync_item_dead_letter` row with `exchangeJob`,
`errorCode`, `offendingFields`, `ownerRef` and `sourceKind`, and MUST NOT store the record's
data or the target's free-text message. Resubmitting a `failed` rejection MUST create a
single-record exchange job for the same target, owner and mapping, scoped to that record, and
set the rejection to `replayed`. When that job rejects the record again, the same rejection
MUST return to `failed` with an attempt appended. Waiving MUST require a non-empty reason and
set the rejection to `discarded`, stamping the actor and time. Replaying an exchange rejection
from the generic dead letter screen MUST resubmit it.

#### Scenario: resubmit a rejection
- GIVEN a rejection in status `failed` on a `bron-rod` job
- WHEN an authorised user resubmits it
- THEN a new enabled exchange job exists whose scope `recordIds` holds only that record
- AND the rejection is `replayed`
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeRejectionServiceTest.php::testResubmitARejection` (phpunit); backend behaviour with no browser surface

#### Scenario: the resubmission is rejected again
- GIVEN a resubmission job for rejection R
- WHEN that job's handler rejects the record again
- THEN rejection R is `failed` again with a second attempt, and no second rejection row exists
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeRejectionServiceTest.php::testTheResubmissionIsRejectedAgain` (phpunit); backend behaviour with no browser surface

#### Scenario: waive without a reason
- GIVEN a rejection in status `failed`
- WHEN a user waives it with an empty reason
- THEN the request is refused with 400 and the rejection stays `failed`
- @e2e exclude covered by `tests/Unit/Controller/ExchangeControllerTest.php::testWaiveWithoutAReason` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-007: The vocabulary ships as integriq seed rows
Integriq MUST seed, as `mapping` rows, the 23 learniq mapping profiles under the slugs listed in
the design, the rejection status translation `learniq-exchange-rejection-status`, and the error
code catalogues `learniq-exchange-error-codes-bron-rod`, `-oso`, `-leerplicht` and
`-integriq`. The read model MUST resolve a rejection's code to a label through those catalogues
and fall back to the bare code when it is not catalogued.

#### Scenario: a catalogued code gets its label
- GIVEN a rejection with code `BRON-102` on a `bron-rod` job
- WHEN the read model lists it
- THEN `errorLabel` is the catalogue's Dutch label and `severity` is `blocking`
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeErrorCodeCatalogueTest.php::testACataloguedCodeGetsItsLabel` (phpunit); backend behaviour with no browser surface

#### Scenario: an uncatalogued code falls back
- GIVEN a rejection with code `BRON-999`
- WHEN the read model lists it
- THEN `errorLabel` is `BRON-999`
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeReadModelTest.php::testRejectionLabels` (phpunit); the rejection with errorCode BRON-999 lists errorLabel BRON-999

### Requirement: REQ-008: Apps read their own jobs through the read model
Integriq MUST serve `GET /api/exchange/jobs`, `GET /api/exchange/jobs/{id}`,
`GET /api/exchange/rejections` and `GET /api/exchange/targets`, each requiring the
`exchange.read` action, each requiring `ownerApp` and returning only rows owned by that app,
with at most 200 rows per call. Resubmit and waive MUST require `exchange.resubmit` and
`exchange.waive`.

#### Scenario: a user without the action
- GIVEN a user who is not granted `exchange.read`
- WHEN the user calls `GET /api/exchange/jobs?ownerApp=learniq`
- THEN the response is 403
- @e2e exclude covered by `tests/Unit/Controller/ExchangeControllerTest.php::testAUserWithoutTheAction` (phpunit); backend behaviour with no browser surface

#### Scenario: another app's job
- GIVEN a job owned by `dossiq`
- WHEN `GET /api/exchange/jobs/{id}?ownerApp=learniq` is called
- THEN the response is 404
- @e2e exclude covered by `tests/Unit/Controller/ExchangeControllerTest.php::testAnotherAppsJob` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-009: A terminal job raises a concluded event
After a run ends `succeeded`, `partial`, `failed` or `refused`, integriq MUST dispatch
`ExchangeJobConcludedEvent` with the owner, job id, target, direction, owner reference,
status, result and gate decision. A migrated job MUST NOT raise it.

#### Scenario: a partial run concludes
- GIVEN a job run that ends `partial`
- WHEN the run finishes
- THEN one `ExchangeJobConcludedEvent` with status `partial` and the counts is dispatched
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeJobRunnerTest.php::testGoldenRunPinsEveryPath` (phpunit); case mapped-partial records exactly one ExchangeJobConcludedEvent, status partial, with recordsProcessed 3, accepted 1, rejected 2

### Requirement: REQ-010: an import job hands its records to the owning app
For `lvs-results` import, `oso` import and `migration-import` import, integriq MUST dispatch
`OCA\Integriq\Event\ExchangeRecordsReceivedEvent` once per run, after the gate allowed the job
and the job's mapping row ran, carrying the job id, owner app, target, direction, owner
reference, scope and the mapped records. It MUST NOT end these jobs with `no-handler`.

#### Scenario: an LVS results import is handed over
- GIVEN a queued `lvs-results` import job owned by `learniq` and a gate that allows two records
- WHEN the job runs
- THEN `ExchangeRecordsReceivedEvent` is dispatched with `ownerApp` `learniq` and both records
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeImportLandingTest.php::testTheRecordsAreHandedToTheOwningApp` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-011: the owning app's answer ends the job
The first `accept(acceptedCount, rejected)` MUST count; later calls MUST be ignored. Each
rejection MUST be stored as an exchange rejection with its code and field names and never a
value. The job MUST end `succeeded` when every record is accepted, `partial` when some are,
and `failed` when none are. A rejection for an unknown record id or without a code MUST be
dropped, and the accepted count MUST be clamped to the records not rejected.

#### Scenario: the owning app accepts one and rejects one
- GIVEN an import job handing over records `a` and `b`
- WHEN the owning app calls `accept(1, [{recordId: b, errorCode: LVS-DUPLICATE}])`
- THEN the job ends `partial` with 1 of 2 accepted
- AND a rejection for `b` with code `LVS-DUPLICATE` is stored
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeImportLandingTest.php::testTheAnswerEndsTheJob` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-012: an unanswered import ends with no-owner-answer
When no listener calls `accept()`, or a listener throws, the job MUST end `failed` with
`exchangeError` starting `no-owner-answer` and no rejections stored.

#### Scenario: learniq does not listen yet
- GIVEN an `oso` import job and no listener
- WHEN the job runs
- THEN the job ends `failed` with `no-owner-answer`
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeImportLandingTest.php::testAnUnansweredImportEndsNoOwnerAnswer` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-013: the authority acknowledgement for a record is reported against its job
When a ROD, Verzuimloket, OSO or UWLR and Edu-V acknowledgement arrives whose kenmerk is
`<jobId>:<recordId>` of an exchange job, and the job's target is carried by that adapter,
integriq MUST dispatch `OCA\Integriq\Event\ExchangeJobAcknowledgedEvent` with `ownerApp`,
`jobId`, `recordId`, `target`, `accepted`, `signaalcode`, `description` and `receivedAt`. A
rejecting acknowledgement MUST also be stored as a rejection of that record on the job
(REQ-006), with the signaalcode as its error code, so the correction loop applies. Integriq MUST
NOT dispatch the event, or store anything, for a kenmerk that names no exchange job, for a job
whose target another adapter carries, or for a job without an owning app. The adapter's own
acknowledgement event MUST still fire.

#### Scenario: DUO rejects a ROD bericht
- GIVEN a `bron-rod` job owned by `learniq` whose record `lp-9` was sent with kenmerk `<jobId>:lp-9`
- WHEN DUO's retour arrives with a rejecting signaalcode
- THEN integriq dispatches one `ExchangeJobAcknowledgedEvent` for that job and record with `accepted` false and the signaalcode, and stores one rejection of `lp-9` on the job with the signaalcode as its error code
- @e2e exclude covered by `tests/Unit/EventListener/ExchangeAcknowledgementListenerTest.php::testDuoRejectingARodBerichtIsReportedAndStoredAsARejection` (phpunit); one ExchangeJobAcknowledgedEvent with accepted false and the signaalcode; one rejection row for lp-9 with the signaalcode as errorCode

#### Scenario: the Verzuimloket accepts a melding
- GIVEN a `leerplicht` job owned by `learniq` whose melding was sent with kenmerk `<jobId>:<recordId>`
- WHEN the Verzuimloket's acknowledgement arrives accepted
- THEN integriq dispatches one `ExchangeJobAcknowledgedEvent` with `accepted` true, and stores no rejection
- @e2e exclude covered by `tests/Unit/EventListener/ExchangeAcknowledgementListenerTest.php::testAnAcceptedVerzuimloketMeldingIsReportedAndStoresNothing` (phpunit); one event with accepted true, no rejection stored

#### Scenario: a kenmerk that is no exchange job
- GIVEN a ROD retour whose kenmerk was sent over the ROD route by another caller
- WHEN it arrives
- THEN no `ExchangeJobAcknowledgedEvent` is dispatched and no rejection is stored
- @e2e exclude covered by `tests/Unit/EventListener/ExchangeAcknowledgementListenerTest.php::testARetourThatAnswersNoExchangeJobChangesNothing` (phpunit); backend behaviour with no browser surface

### Requirement: An import job may hand a school's classes to learniq as class-roster records

The exchange target catalogue MUST know `class-roster` with the direction `import`, and an import job of that target MUST hand its records to the owning app through `ExchangeRecordsReceivedEvent`, as the other landed imports do. A OneRoster read of `classes` and `enrollments` MUST map to one record per class that is not `tobedeleted`, holding `externalId` (the class's `sourcedId`), `externalSource`, `name`, `academicYear`, `programmeYear`, and the active `student` and `teacher` enrollments as `learnerIds` and `teacherIds`, each named by the user's `username` when the read carries it, else by its `sourcedId`. Other roles and `tobedeleted` enrollments MUST be left out.

#### Scenario: A class with a leaver
- GIVEN a OneRoster read with class 3H1 (school year ending 2027, grade 09), two active pupils, one pupil `tobedeleted`, a teacher and an aide
- WHEN integriq maps it for source `magister`
- THEN one record for 3H1 holds the two pupils and the teacher, academic year 2026-2027 and programme year 9, and no aide or leaver
- @e2e exclude covered by `tests/Unit/Service/Exchange/OneRosterClassRosterTest.php::testEachActiveClassIsOneRecordWithItsCurrentMembers` (phpunit); 3H1 (schoolYear 2027, grade 09) maps to one record with the two active pupils and the teacher, academicYear 2026-2027, programmeYear 9; the tobedeleted pupil, the aide and the tobedeleted class are left out

#### Scenario: The records reach learniq
- GIVEN an import job of target `class-roster` owned by learniq
- WHEN the job runs
- THEN its records are handed to learniq through `ExchangeRecordsReceivedEvent`, and learniq's answer is the job's result
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeImportLandingTest.php::testAClassRosterImportReadsItsSourceAndHandsTheClassesToLearniq` (phpunit); a class-roster import job dispatches one ExchangeRecordsReceivedEvent holding the class records, and learniq's accept ends the job succeeded

### Requirement: A class-roster import job reads the school's classes from the OneRoster source its scope names

A `class-roster` import job MUST name in its scope the slug of a OneRoster 1.1 source in register integriq (`source`) and MAY name the student administration its records carry (`externalSource`, the slug when absent). After the owning app's gate allowed the job, integriq MUST read `classes`, `enrollments` and `users` from that source below `/ims/oneroster/v1p1`, page by page with `limit` and `offset` until a page answers fewer rows than asked, map them as the requirement above says, and hand one record per class (`recordId` the class's `sourcedId`) to the owning app; records the gate answered are not used for this target. The read MUST stay out of the call log and MUST NOT be stored. A job whose scope names no source MUST end `failed` with `source-missing`; a source that is missing, refuses, answers without the collection, or needs more pages than the read allows MUST end the job `failed` with `source-read-failed` and the source's own message, and no record MUST be handed over: a partial read would read as classes whose pupils all left.

#### Scenario: The job reads its source and hands the classes to learniq
- GIVEN a queued `class-roster` import job owned by learniq with scope `source: oneroster-school, externalSource: magister`, and a gate that allows it
- AND the source answers class 3H1 with an active pupil, a leaver and a teacher
- WHEN the job runs
- THEN one record `cls-3h1` for 3H1 is handed to learniq through `ExchangeRecordsReceivedEvent`, holding the active pupil by username and the teacher, with `externalSource` `magister`
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeImportLandingTest.php::testAClassRosterImportReadsItsSourceAndHandsTheClassesToLearniq` (phpunit); the job with scope source oneroster-school / externalSource magister hands over exactly record cls-3h1 with learnerIds [vo-leerling-121] (the leaver dropped), teacherIds [u-t1] and externalSource magister

#### Scenario: A school with more classes than one page
- GIVEN a source holding 101 classes and a page size of 100
- WHEN the job reads it
- THEN two pages are asked (offset 0 and 100) and 101 records are handed over
- @e2e exclude covered by `tests/Unit/Service/Exchange/OneRosterClassRosterReadTest.php::testALongCollectionIsReadPageByPage` (phpunit); 101 classes are read at offsets 0 and 100 and become 101 records

#### Scenario: A job without a source, or with a failing source, hands nothing over
- GIVEN a `class-roster` import job whose scope names no source, or whose source answers 401
- WHEN the job runs
- THEN the job ends `failed` with `source-missing`, or `source-read-failed` naming the source, the path and the status
- AND no `ExchangeRecordsReceivedEvent` is dispatched
- @e2e exclude covered by `tests/Unit/Service/Exchange/ExchangeImportLandingTest.php::testAClassRosterImportWithoutASourceFails` and `::testAFailingSourceEndsTheClassRosterImportFailed` (phpunit); no source ends failed source-missing, a 401 ends failed 'source-read-failed: oneroster-school answered /ims/oneroster/v1p1/classes with status 401.', and neither dispatches the event
