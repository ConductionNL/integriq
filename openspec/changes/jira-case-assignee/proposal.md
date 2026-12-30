# Proposal: a Jira case's assignee, people and fields land in dossiq's own fields

## Why
Measured on cloud.conduction.nl on 28 Dec 2026, over the 8,969 cases the Jira sync wrote:
- Every case shows an empty assignee in dossiq, also the 3,823 whose issue has one: the behandelaar only lands in a free property and in the owner.
- An unassigned issue's case is owned by its reporter. Ruben decided (28 Dec 2026) that an issue unassigned in Jira or GitHub is unassigned on cloud, and that the owner follows the same rule.
- People without an account get an invented uid (`jan-jansen`, `ex-…`) from their display name.
- Every case has priority `normal`, while 283 are hoog, 182 kritiek and 122 laag in Jira: dossiq derives `priority` from `impact` and `urgency` on every save, and the sync wrote only a free `prioriteit` property.
- In `caseTypes: single` mode no property carries its `propertyDefinition`, and the first response, acceptance criteria and board meeting fields are dropped.
- Restricted issues are skipped. Ruben decided they are imported as `vertrouwelijk`.
- Duplicate and Cloners links land in `associatedCases` without their type.
- The Jira issue type selects the case type (Ruben, 28 Dec 2026: Taak, Bug, Wens, Vraag; epics keep their own case type).

Stories: ConductionNL/integriq#5686 (Jira side) and ConductionNL/integriq#5692.

## What changes
- `jira-issue-facts` resolves the assignee, reporter and status-history actors through `resolveUser` (user map, e-mail, display name), as `jira-comment-to-note` and `crm-assignee` do. A person without an account gives no uid.
- `jira-issue-to-case` writes `assignee` (null when unassigned), `initiatorDisplayName`, `priority` with the `impact` and `urgency` that derive it, `confidentiality`, and routes `caseType` through `typeCaseTypes`. In single mode every property carries its `propertyDefinitions` id when one is configured. It stops writing the `prioriteit`, `melder` and `behandelaar` properties (nothing reads them), the `type` property when the case type is routed, and the `jira-status:`, `jira-resolution:` and `component:` tags.
- `jira-issue-upsert` imports restricted issues, owns a case by its assignee's account or else `settings.caseOwner` (never the reporter), and writes the reporter's initiator role (`jira-issue-to-initiator`).
- `jira-case-relations` writes Duplicate and Cloners links to `relatedCases`; `jira-watchers-to-followers` resolves watchers through `resolveUser`.
- `case-to-jira-assignee` and `jira-case-assignee` read `assignee`, start on a changed `assignee`, and unassign the issue when it is emptied.

## Out of scope
- `@self.created` and `@self.updated` keep the import date: OpenRegister stamps both on save and drops them from a payload (`SaveObject::prepareNewObject`, `SaveObjects::STRUCTURAL_METADATA_FIELDS`). Setting them from Jira needs an OpenRegister change.
- `firstResponseAt` stays unwritten: dossiq marks it `readOnly`, and OpenRegister refuses any changed value of a readOnly property on update, the first fill included, so a resync would fail on every existing case with a first response. The value stays in the `eersteReactie` property.
- `mergedInto` is not written for a duplicate: it is readOnly and belongs to dossiq's merge.
- Issue type, component, sprint, fixVersion, estimate and t-shirt size as case properties: they are designed into dossiq and planninq separately.
- External ids (`externeSleutel`, `originSystem`, `identifier`): a later package moves them.
- The GitHub side of #5686.
- Running the resync on cloud: the coordinator does that after the release.
