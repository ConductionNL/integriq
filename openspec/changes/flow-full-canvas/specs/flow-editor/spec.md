# flow-editor

## ADDED Requirements

### Requirement: Every flow integriq opens is shown on the full canvas

Integriq SHALL open every flow it shows or links (package flows, a source's webhook flow, the Flows index rows and the FlowRuns run actions) on the shared `FlowDetail` page, rendered in the board look with `layout: "full"`, with no app sidebar.

#### Scenario: A run from FlowRuns opens on the full canvas

- **GIVEN** a run listed on the FlowRuns page
- **WHEN** the user chooses Open run
- **THEN** the run SHALL open on its flow's full canvas at `/flows/{id}?run={uuid}`

@e2e exclude The browser walkthrough runs after the nextcloud-vue release that ships `layout: "full"`; the component behaviour is asserted in nextcloud-vue tests/components/CnFlowBoardFullLayout.spec.js.
