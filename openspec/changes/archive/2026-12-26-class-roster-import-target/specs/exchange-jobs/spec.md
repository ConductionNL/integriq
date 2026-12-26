## ADDED Requirements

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
