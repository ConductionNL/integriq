# job-board-connectors Specification

## Purpose

A recruiter who publishes a vacancy in humaniq gets it on werk.nl, LinkedIn and Indeed in one go. integriq holds the job board sources, their credentials and the mapping from a humaniq vacancy to each board's format; its flow steps resolve the source and mapping per item; and it publishes an anonymous XML feed for a board that pulls vacancies instead of taking a push. Created by archiving change connectors-job-board-multiposting.

## Requirements

### Requirement: A flow step can pick its source and mapping per item (REQ-JBC-001)

The `openconnector.source-call` and `openconnector.apply-mapping` nodes MUST accept a `source` or `mapping` reference that is a template over the item, MUST render and resolve it per item, and MUST resolve each distinct value only once per run. An item whose reference does not resolve MUST fail on its own with the unresolved name under the step's error policy. A plain reference MUST behave as before.

#### Scenario: one vacancy goes to two boards
- GIVEN humaniq's flow iterating a vacancy over the channels `werk-nl` and `linkedin`
- WHEN the source call step runs with source `jobboard-{{ json.channel }}`
- THEN the werk-nl item is sent through `jobboard-werk-nl` and the LinkedIn item through `jobboard-linkedin`
- @e2e exclude covered by `tests/Unit/Flow/SourceCallNodeTest.php::testTemplatedSourceSendsEachItemThroughItsOwnSource` (phpunit); with source jobboard-{{ json.channel }} the werk-nl item is sent through jobboard-werk-nl and the linkedin item through jobboard-linkedin, each to its own source id

#### Scenario: a board without a source
- GIVEN a vacancy whose channels include a board with no configured source
- WHEN the step runs with `onError: continue`
- THEN that item is an error item saying "no source configured" with the name, and the other boards are posted
- @e2e exclude covered by `tests/Unit/Flow/SourceCallNodeTest.php::testUnresolvedTemplatedSourceFailsOnlyItsItemUnderContinue` (phpunit); under onError continue the indeed item, whose jobboard-indeed source does not exist, becomes an error item saying No source configured: "jobboard-indeed", while the werk-nl and linkedin items are posted (201)

### Requirement: LinkedIn and Indeed are job board templates (REQ-JBC-002)

Integriq MUST ship dormant templates for LinkedIn and Indeed with credentials by broker reference, and a mapping per board from humaniq's `Vacancy`. werk.nl is not shipped: UWV publishes no employer posting interface or format to build or record against, and a board without a source is an error item under `onError: continue` (REQ-JBC-001), so a flow that names `werk-nl` still posts to the other boards. For a board that pulls vacancies, integriq MUST publish a feed listing only published vacancies whose channels include that board, without applicant data.

#### Scenario: Indeed reads the feed
- GIVEN two published vacancies, one listing `indeed` in its channels
- WHEN Indeed requests `/api/endpoint/jobfeeds/indeed.xml`
- THEN the feed lists that one vacancy and nothing else
- @e2e exclude public feed without a screen; covered by Newman and by `tests/Unit/Settings/JobBoardSetsTest.php::testTheFeedEndpointListsPublishedIndeedVacanciesOnly` (phpunit)

#### Scenario: werk.nl has no template
- GIVEN a vacancy whose channels list `werk-nl` and `linkedin`
- WHEN the posting step runs with `onError: continue`
- THEN the werk.nl item is an error item naming the missing source and the LinkedIn item is posted
- @e2e exclude covered by `tests/Unit/Flow/SourceCallNodeTest.php::testWerkNlHasNoTemplateSoOnlyItsItemFails` (phpunit); no shipped jobboard source fragment declares jobboard-werk-nl; under onError continue the werk.nl item comes back as an error item naming that source and the LinkedIn item is posted (201); backend behaviour with no browser surface
