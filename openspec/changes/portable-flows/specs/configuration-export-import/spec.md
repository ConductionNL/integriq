## MODIFIED Requirements

### Requirement: A configuration export carries its flows (REQ-CEI-FLOWS)

A configuration export MUST include, under `flows`, every OpenRegister flow that is a member of the configuration (its `configuration` is the exported configuration's id), in OpenRegister's portable form: uuid, slug, app, configuration and definition, without owner, organisation, sharing, run state or webhook address tokens. References in its nodes to the configuration's sources, mappings, rules, endpoints and synchronizations MUST be written as slugs. Membership MUST NOT be inferred from what the nodes reference. A configuration without flows MUST keep the index it had before.

#### Scenario: A flow travels to another instance
@e2e exclude covered by a PHPUnit round trip through the directory format and OpenRegister's Newman round trip
- **GIVEN** a flow that is a member of configuration `jira` and whose fetch step names the synchronization `jira-issues`
- **WHEN** the configuration is exported and imported on an instance where that synchronization has another id
- **THEN** the imported flow names the new id, keeps its slug and its membership of `jira`, and is a disabled draft

## ADDED Requirements

### Requirement: A configuration export carries its member flows

A flow from an export made before flows carried their identity MUST take the key it was filed under as its slug, and the configuration every entity of the document names (when there is exactly one) as its membership.

#### Scenario: An older export
@e2e exclude covered by FlowHandlerTest and ConfigurationServiceTest
- **GIVEN** a document whose flow `issues-poll` has no slug and no configuration, and whose entities all belong to `jira`
- **WHEN** it is imported
- **THEN** the flow is matched and stored with slug `issues-poll` and configuration `jira`

### Requirement: The import preview shows what happens to each flow

The import preview MUST list, per flow slug, OpenRegister's report: whether the flow is new, changed, unchanged or failed, which fields change, and which draft version it ends up on. The import answer MUST list what the import did to each flow. The import dialog MUST show both.

#### Scenario: A changed published flow
@e2e exclude covered by importPreviewDialogFlows.spec.js
- **GIVEN** the document changes the steps of a flow that is published as version 4
- **WHEN** the import is previewed
- **THEN** the dialog says the flow is changed and gets new draft version 5, and that the published version keeps running until the draft is published

### Requirement: An import onto a published flow becomes a new draft version

An import that changes the steps of a published flow MUST NOT be refused: OpenRegister opens a new draft version next to the published one, and nothing is published by the import. A new flow MUST arrive disabled, as a draft. An existing flow MUST keep its enabled state.

#### Scenario: Re-importing a changed configuration
@e2e exclude covered by OpenRegister's Newman collection openregister-portable-flows
- **GIVEN** an imported flow that was published
- **WHEN** a configuration with changed steps for it is imported
- **THEN** the import succeeds and the flow has a new draft version

### Requirement: occ is not the path for flows

`integriq:config:export` MUST NOT write flows and `integriq:config:import` MUST skip the flows of a directory, and both MUST say that flows are exported and imported through the screen or the API.

#### Scenario: Importing a directory with flows
@e2e exclude covered by ConfigCommandsTest
- **WHEN** `occ integriq:config:import` reads a directory that holds a flow
- **THEN** the flow is not previewed or imported, and the command says how many flows it skipped and where they go

### Requirement: A configuration names flows by slug

A configuration package MAY name a flow by slug wherever it names one: a sub-flow step's `flowId` or `flow`, a trigger-object step's `ignoreWritesFrom`, and a source's `webhook.flow`. OpenRegister resolves the step references when the step runs; integriq resolves a source's `webhook.flow` through `FlowReferenceResolver`, in the source's organisation and preferring integriq's flows. A uuid keeps working. Because a flow keeps its slug across a re-import and new versions, the reference keeps naming it.

#### Scenario: A source names its webhook flow by slug
@e2e exclude covered by FlowReferenceResolverTest
- **GIVEN** a source with `webhook.flow: jira-webhook` in organisation A
- **WHEN** the webhook flow is resolved
- **THEN** it is the flow of organisation A whose slug is `jira-webhook`
