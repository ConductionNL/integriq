# rostering-planninq-target Specification

## Purpose
The dormant rostering adapter delivers a school timetable from Zermelo, Untis, Xedule or TimeEdit into planninq, the fleet's timetable owner (decision D10). Presets map each vendor's lesson onto planninq's timetable session shape (planninq contract v1), a per-source target configuration links school codes to fleet ids, and delivery runs through planninq's typed event (ADR-041). Learniq asks for a delivery through integriq's own typed event. This supersedes requirement REQ-002 of `integriq-adapter-rostering-imports`, which mapped onto learniq's rostering-import payload.

## Requirements

### Requirement: One mapping preset per rostering source (REQ-001)
The system MUST ship `lib/roster-mapping-presets.seed.json` with a preset for each of `roster-zermelo`, `roster-untis-oneroster`, `roster-xedule` and `roster-timeedit`, each targeting `planninq.timetableSession` at contract version 1 and naming at least `externalRef`, `subject`, `startsAt` and `endsAt`. `RosterMappingPresetRegistry` MUST return a preset by source id and refuse an unknown id.

#### Scenario: Every source has a preset
- GIVEN the seed file
- WHEN the registry loads it
- THEN it holds exactly the four rostering source ids
- AND each preset names `externalRef`, `subject`, `startsAt` and `endsAt`
- @e2e exclude covered by `tests/Unit/Sources/Roster/RosterMappingPresetRegistryTest.php::testEveryRosteringSourceHasAPlanninqPreset` (phpunit); backend behaviour with no browser surface

#### Scenario: An unknown source is refused
- GIVEN the registry
- WHEN a preset for `roster-unknown` is requested
- THEN it throws
- @e2e exclude covered by `tests/Unit/Sources/Roster/RosterMappingPresetRegistryTest.php::testUnknownSourceIsRefused` (phpunit); backend behaviour with no browser surface

### Requirement: The mapper turns a vendor lesson into a planninq session (REQ-002)
`RosterSessionMapper` MUST apply a preset to one vendor record: `text` takes a scalar or the first element of a list, `datetime` turns Unix seconds or a parseable date into ISO 8601, `status` yields `cancelled` for a value in `cancelledValues` and `scheduled` otherwise. It MUST fill `cohortId` and `teacherUserId` only from the target configuration's maps, never from the vendor record. The adapter's output MUST NOT carry the former learniq payload names `startTime` or `endTime`.

#### Scenario: A Zermelo appointment becomes a planninq session
- GIVEN the Zermelo preset and an appointment with `start` in Unix seconds, `subjects` `["wi"]`, `groups` `["3a"]` and `cancelled` true
- WHEN it is mapped with a group map `{"3a": "cohort-1"}`
- THEN the session has `startsAt` in ISO 8601, `subject` `wi`, `groupReference` `3a`, `cohortId` `cohort-1` and `status` `cancelled`
- @e2e exclude covered by `tests/Unit/Sources/Roster/RosterMappingPresetRegistryTest.php::testZermeloAppointmentBecomesAPlanninqSession` (phpunit); backend behaviour with no browser surface

#### Scenario: Each mock source maps to the same session shape
- GIVEN the mock client
- WHEN lessons are imported for each of the four sources
- THEN every session carries `externalRef`, `subject`, `startsAt` and `endsAt`
- AND none carries `startTime` or `endTime`
- @e2e exclude covered by `tests/Unit/Sources/Roster/RosterImportSourceAdapterTest.php::testEverySourceMapsOntoPlanninqSessions` (phpunit); all four mock sources yield sessions with externalRef, subject, startsAt and endsAt and without startTime or endTime

### Requirement: A per-source target configuration links school codes to fleet ids (REQ-003)
`RosterTargetConfiguration` MUST name planninq as the target and read `roster.<systemId>.group_map` and `roster.<systemId>.teacher_map` from integriq app config as JSON objects, treating an unreadable value as empty. Maps passed with a delivery MUST be merged over the stored maps, the delivery's entries winning.

#### Scenario: A delivery's map wins over the stored one
- GIVEN a stored group map `{"3a": "old", "3b": "b"}`
- WHEN a delivery passes `{"3a": "new"}`
- THEN the effective map is `{"3a": "new", "3b": "b"}`
- @e2e exclude covered by `tests/Unit/Sources/Roster/RosterTargetConfigurationTest.php::testDeliveryMapWinsOverTheStoredOne` (phpunit); backend behaviour with no browser surface

### Requirement: Delivery goes to planninq through planninq's typed event (REQ-004)
`PlanninqTimetableTarget` MUST look `OCA\Planninq\Event\TimetableUpsertRequestedEvent` up by name, construct it with `sourceApp: integriq`, the source id, the sessions and a correlation id, dispatch it, and return planninq's result. When the class is absent or the event comes back unhandled it MUST fail closed with `planninq-absent`, never reporting a delivered timetable.

#### Scenario: Planninq answers the delivery
- GIVEN planninq's event class exists and a listener answers it
- WHEN two sessions are delivered for `roster-zermelo`
- THEN the result is planninq's upsert result
- @e2e exclude covered by `tests/Unit/Sources/Roster/PlanninqTimetableTargetTest.php::testPlanninqAnswerIsReturned` (phpunit); two sessions for roster-zermelo dispatch planninq's typed event and its upsert result comes back

#### Scenario: Planninq is not installed
- GIVEN planninq's event class does not exist
- WHEN a delivery is attempted
- THEN it fails with `planninq-absent`
- @e2e exclude covered by `tests/Unit/Sources/Roster/PlanninqTimetableTargetTest.php::testAbsentPlanninqFailsClosedWithoutDispatching` (phpunit); without planninq's event class nothing is dispatched and the delivery fails planninq-absent

### Requirement: Learniq asks for a delivery through integriq's typed event (REQ-005)
Integriq MUST publish `OCA\Integriq\Event\RosterImportRequestedEvent` (contract version 1) and a listener that runs `RosterDeliveryService::deliver()` for the event's source, options and correlation id, and always answers: `status: delivered` with planninq's result, or `status: failed` with an `errorCode` (`unknown-source`, `fetch-failed`, `planninq-absent`, `planninq-refused`).

#### Scenario: A learniq timetable-import job lands in planninq
- GIVEN planninq is installed
- WHEN learniq dispatches `RosterImportRequestedEvent` for `roster-zermelo`
- THEN the result has `status: delivered`, `target: planninq`, `flavour: mock` and planninq's counts
- @e2e exclude covered by `tests/Unit/Sources/Roster/RosterDeliveryServiceTest.php::testLearniqRequestLandsInPlanninq` (phpunit); backend behaviour with no browser surface

#### Scenario: An unknown source is answered, not dropped
- GIVEN any instance
- WHEN the event names `roster-unknown`
- THEN it is handled with `status: failed` and `errorCode: unknown-source`
- @e2e exclude covered by `tests/Unit/Sources/Roster/RosterDeliveryServiceTest.php::testUnknownSourceIsAnsweredNotDropped` (phpunit); backend behaviour with no browser surface

### Requirement: The adapter can be constructed on an instance (REQ-006)
`Application` MUST bind the abstract `RosterImportClient` so `RosterImportSourceAdapter` and `RosterDeliveryService` resolve from the container. Until a live binding exists it MUST resolve to `RosterImportClientMock`, whatever `roster.import.feature_flag` says.

#### Scenario: The client binding resolves to the mock
- GIVEN the application's service registrations
- WHEN `RosterImportClient` is resolved
- THEN a `RosterImportClientMock` is returned
- @e2e exclude covered by `tests/Unit/Adapters/AdaptersBindingsLiveOrMockTest.php::testTheFlagPicksLiveOrMock` (phpunit); with the roster flag at its default the RosterImportClient binding resolves to RosterImportClientMock

### Requirement: A live rostering client reads lessons from the school's scheduling package (REQ-007)

Integriq MUST ship a live `RosterImportClient` for Zermelo and bind it when the source's live flag is on. The client MUST read the lessons for the requested period from the school's own Zermelo address with a brokered token. With the flag off, the mock MUST stay bound.

#### Scenario: a school's Zermelo week reaches planninq
- GIVEN a Zermelo source with the live flag on and a brokered token
- WHEN learniq asks for the timetable of next week
- THEN the lessons Zermelo returns arrive in planninq as sessions

#### Scenario: the flag off keeps the mock
- GIVEN the same source with the live flag off
- WHEN the import runs
- THEN the mock answers and Zermelo is not called
- @e2e exclude covered by `tests/Unit/Adapters/AdaptersBindingsLiveOrMockTest.php::testTheFlagPicksLiveOrMock` and `tests/Unit/Adapters/Roster/RosterImportClientMockTest.php::testEachSourceMatchesTheFixture` (phpunit); with roster.import.feature_flag off (unset, empty or not 1/true) the container binds RosterImportClientMock, never the Zermelo client, and the mock answers roster-zermelo from its fixture without a call
