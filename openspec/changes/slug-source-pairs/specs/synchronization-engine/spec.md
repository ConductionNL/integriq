# synchronization-engine (delta)

## ADDED Requirements

### Requirement: A source pair named by slug matches like one named by id

An object write SHALL trigger a synchronization whose `sourceId` names the object's register and schema by slug as it does one that names them by id, and a `triggerFromRelatedObjects` key naming the pair by slug SHALL fire like one naming it by id.

#### Scenario: a synchronization whose source names slugs runs on an object write
- GIVEN a synchronization with `sourceType` `register/schema` and `sourceId` `integriq/eol_cycle`
- WHEN an object in that register and schema is saved
- THEN the synchronization runs, as it does for a `sourceId` written with the register and schema ids
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceObjectEventTest.php::testASynchronizationNamingSlugsRunsOnAnObjectWrite` (phpunit); backend event path with no browser surface

#### Scenario: related-object triggers named by slug
- GIVEN a synchronization whose `triggerFromRelatedObjects` key names a register and schema by slug
- WHEN an object in that pair is saved
- THEN the trigger fires
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceObjectEventTest.php::testARelatedObjectTriggerNamedBySlugFires` (phpunit); backend event path with no browser surface
