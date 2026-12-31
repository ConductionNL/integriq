---
status: ready
---

# GemeenteOplossingen (GO) RIS import

## MODIFIED Requirements

### Requirement: The mappings SHALL produce decidesk shapes from OpenBesluitvorming records

Every OpenBesluitvorming mapping SHALL produce a decidesk Meeting, AgendaItem or
Decision (`decisionType: motion`), and every synchronization SHALL use
`targetType: register/schema` with a `decidesk/<schema>` target. A meeting that
took place before the import SHALL arrive with the lifecycle `closed`.

#### Scenario: A GO meeting becomes a decidesk meeting

- **GIVEN** a GO meeting record from the export, whose `payload.name` holds the convocation as HTML
- **WHEN** the meeting mapping runs
- **THEN** the Meeting's title is that text without tags, cut at 255 characters, its scheduled date and location come from `payload.start_date` and `payload.location`, and its external reference is the entity id
- **AND** a meeting with status `cancelled` gets the lifecycle `cancelled`, a past meeting the lifecycle `closed`, any other the lifecycle `scheduled`
- @e2e exclude configuration bundle with no route or screen; verified in DecideskRisImportBundleTest

## ADDED Requirements

### Requirement: A meeting held before the import SHALL arrive closed

The meeting mapping SHALL judge a meeting on its `payload.end_date`, or else its
`payload.start_date`, against the moment it runs.

#### Scenario: A past meeting arrives closed

- **GIVEN** an OpenBesluitvorming meeting record whose end date, or else start date, lies before the import
- **WHEN** the meeting mapping runs
- **THEN** the Meeting's lifecycle is `closed`
- **AND** a cancelled meeting stays `cancelled`, a future meeting, a meeting that has started but not ended and a meeting without dates stay `scheduled`
- @e2e exclude configuration bundle with no route or screen; verified in DecideskRisImportBundleTest::testAPastMeetingArrivesClosed
