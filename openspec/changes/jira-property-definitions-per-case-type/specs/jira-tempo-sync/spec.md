## ADDED Requirements

### Requirement: A Jira case property carries the definition of its own case type (REQ-JTS-082)

In `caseTypes: single` mode `jira-issue-to-case` MUST give each property the definition `settings.propertyDefinitions[<case type uuid>][<name>]` names, where the case type is the one the issue routes to (`typeCaseTypes`, else `caseType`). When that is absent it MUST use a flat `settings.propertyDefinitions[<name>]`; without either the property MUST stay name-only. The Jira component MUST land in `component` as `settings.components.values[<lower-case name>]`, else `settings.components.unknown`, else the Jira name itself. The package MUST ship no uuids; the README names the values for dossiq's `conduction-issues` case types.

#### Scenario: A Bug case carries Bug's definitions
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseFieldsTest
- **GIVEN** `propertyDefinitions` keyed by case type uuid and an issue routed to Bug
- **WHEN** `jira-issue-upsert` maps its case
- **THEN** each property carries Bug's definition uuid for its name

#### Scenario: A flat map still works
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseFieldsTest
- **GIVEN** a flat `propertyDefinitions` map
- **WHEN** an issue of any case type syncs
- **THEN** its properties carry the definitions of that map

#### Scenario: A Jira component lands as an app id
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseFieldsTest
- **GIVEN** `components.values` maps `backend` to `openregister` and `components.unknown` is `overig`
- **WHEN** an issue with component `Backend` syncs, and one with component `Facturatie`
- **THEN** the first case's `component` is `openregister` and the second's is `overig`
