---
status: done
---

# rule-editor-ui Specification

## Purpose
Provides the rule editor frontend for Integriq, where users edit a rule's fields with dirty-state tracking, build JsonLogic condition trees through a recursive editor of and/or groups and typed leaf conditions, and configure action-type-specific forms (authentication, mapping, save-object, synchronization, file operations, and more). It also manages dynamic repeating lists with auto-appended blank rows and lets users attach existing rules to an endpoint via the OpenRegister object API.


## Requirements

### Requirement: Rule detail page load, edit, and save lifecycle (REQ-RULEUI-001)

The rule detail page SHALL fetch the active rule, expose its fields for editing,
track a dirty flag, normalise the rule's `conditions` between string/array/object
representations, and persist changes through the object store. Save persists local
state and Discard restores it from the last persisted version; both are available
only while the page is dirty. A load failure surfaces an error message with a
retry affordance.

The page SHALL additionally expose the rule's `action` — a `required` property on the
`rule` schema that the page previously had no editor for — and SHALL offer `timing` as a
closed two-value select rather than free text. It SHALL take its conditions normaliser
from the shared `views/Rule/ruleDraft.js` rather than carrying its own copy.

#### Scenario: Editing a field marks the page dirty
@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the user changes a rule field via `updateField`
- THEN the local copy is updated AND the `dirty` computed flag becomes true

#### Scenario: Discard is unavailable with no unsaved edits
@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the page is not dirty
- THEN the Discard action is disabled AND `resetEdits` is a no-op

#### Scenario: Discard restores the last persisted version
@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the user discards while the page is dirty
- THEN the local copy is replaced by the pristine snapshot AND any raw-conditions
  JSON input is re-rendered from the restored condition tree

#### Scenario: Conditions are normalised on input
@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the user types raw conditions JSON
- THEN `normaliseConditions` parses string/array/object/`and`/`or` shapes into the
  canonical condition tree, and an empty value yields an empty condition set

#### Scenario: Load failure offers retry
@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the initial `load()` fails
- THEN an error message is shown AND `onRetry` re-issues the fetch

#### Scenario: The required action field is editable

@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the user opens a rule on the detail page
- THEN `action` is offered as a select over the four request methods, and saving persists
  the picked value

Notes: `RuleDetailPage.vue` (16 methods/computeds/watchers).

### Requirement: JsonLogic condition-tree editing (REQ-RULEUI-002)

The condition editor SHALL render a recursive tree of `and`/`or` groups and leaf
conditions. Group nodes support operator selection, adding leaves/sub-groups, and
removing children. Leaf nodes resolve the active operator's argument schema
(unary/binary/var), parse JSON slot values, coerce typed values, and emit
structured update patches to the parent.

#### Scenario: Adding a child to a group
@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the user invokes `addLeaf` or `addGroup` on a condition group
- THEN a new child node is appended and an update is emitted to the parent

#### Scenario: Operator change reshapes leaf arguments
@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the user picks a different operator on a leaf via `onOperatorPick`
- THEN `argsForKind` rebuilds the argument slots for the new operator kind, carrying
  forward the prior var/value where compatible, and `emitUpdate` propagates the patch

#### Scenario: Invalid JSON slot input is rejected gracefully
@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the user enters non-array/non-JSON text into a JSON slot
- THEN the malformed value is not committed to the condition tree

Notes: `RuleConditionGroup.vue` (11), `RuleConditionLeaf.vue` (19).

### Requirement: Action-type configuration and per-action-type forms (REQ-RULEUI-003)

The action configuration panel SHALL present the available rule action types, swap in the
matching action form component for the selected type, and relay the form's slot updates
(mapping id, flow id, raw JSON) back to the rule. Each action form reads and emits
its own action-specific configuration shape.

Picking a type SHALL propagate to the rule's **top-level** `type` property, not only to
`configuration.type`. `EndpointService::handleRuleProcessing()` dispatches on the
top-level field and throws `Unsupported rule type:` for an empty one, so a rule saved with
only `configuration.type` set can never execute. `configuration.type` continues to be
written, for `RuleService::processCustomRule()`'s `custom` sub-dispatch and for the
panel's own selection state. Where `configuration.type` is absent, the panel SHALL fall
back to the rule's top-level `type`, so rules written before this panel existed do not
render an empty picker.

The canonical action-type list SHALL live in `views/Rule/ruleDraft.js`, shared with the
Rules index modal.

#### Scenario: Selecting an action type swaps the form

@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the user picks an action type via `onTypePick`
- THEN `formComponent` resolves to the matching action form and the action config is
  reset/seeded for that type

#### Scenario: The picked type reaches the property the engine reads

@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the user picks an action type on the rule detail page and saves
- THEN the persisted rule carries that value at its top-level `type`, and invoking the
  rule dispatches the matching handler instead of throwing `Unsupported rule type:`

#### Scenario: A legacy rule's type populates the picker

@e2e tests/e2e/rule-detail-editor.spec.ts
- GIVEN a rule with a top-level `type` and no `configuration.type`
- WHEN the detail page renders the action panel
- THEN the picker shows that type as selected

#### Scenario: A form edits only its own configuration shape

@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the user edits a field in an action form
- THEN the form emits an update carrying only that action's configuration keys

Notes: `RuleActionConfig.vue` + 18 `actionForms/`.

### Requirement: Rule edit modal with dynamic list management (REQ-RULEUI-004)

The rule edit modal SHALL load an existing rule (or initialise a blank one), bind
its action-type-specific fields, and manage dynamic repeating lists (API keys,
header/property mappings) by auto-appending a blank trailing row and pruning empty
interior rows as the user types.

#### Scenario: Auto-append a blank row
- WHEN the user fills the last row of a dynamic list (API keys / mappings)
- THEN a new blank trailing row is appended automatically

#### Scenario: Prune empty interior rows
- WHEN an interior row of a dynamic list is left empty
- THEN that empty row is removed, keeping only filled rows plus the trailing blank

Notes: `EditRule.vue` (22).

### Requirement: Attach existing rules to an endpoint (REQ-RULEUI-005)

The add-endpoint-rule dialogs SHALL fetch the available rules, let the user select
one or more, and persist the selection onto the endpoint object via the OpenRegister
object API. Success and failure are surfaced via toast notifications; the dialog
guards save when nothing is selected or the endpoint id is missing.

#### Scenario: Save attaches selected rules to the endpoint
@e2e tests/e2e/rule-editor-modal.spec.ts
- WHEN the user confirms a selection and an endpoint id is present
- THEN the endpoint object is updated with the chosen rule ids and a success toast shows

#### Scenario: Save is guarded
@e2e tests/e2e/rule-editor-modal.spec.ts
- WHEN no rule is selected or the endpoint id is missing
- THEN `onSave` is a no-op

Notes: `AddEndpointRule.vue` (3), `v2/AddEndpointRuleModal.vue` (9).

### Requirement: An administrator can start a flow from an endpoint rule (REQ-AFT-001)

The rule editor MUST offer the `flow` action with a labelled picker of the instance's flows, MUST write the picked flow's id to `configuration.flow`, and MUST refuse to save a flow rule that names no flow.

#### Scenario: a partner's webhook starts the intake flow
- GIVEN an endpoint `/meldingen` and a flow "Melding intake"
- WHEN an administrator adds a rule with action Flow and picks "Melding intake", and a partner then posts to `/meldingen`
- THEN the flow runs with the partner's request as its input

### Requirement: Rules index offers a complete create/edit modal (REQ-RULEUI-006)

The rule create modal SHALL be a wide bespoke modal exposing every field needed to
author a runnable rule: name, description, JsonLogic conditions, timing, execution order,
action, and action type. Timing, action and type SHALL be closed-vocabulary selects, not
free-text inputs. The standalone Rules index went with the old-pages removal (Ruben,
7 Dec 2026), so the modal is opened from the endpoint's "Add rule" dialog through its
"New rule" button: the rule is created in OpenRegister and comes back pre-selected in that
dialog, so one Save attaches it to the endpoint. The requirement keeps its title so
existing `@e2e` anchors stay valid. A rule is edited afterwards on the rule detail page.

#### Scenario: Creating a runnable rule without a second screen

- GIVEN an endpoint
- WHEN the user opens "Add rule" on it, presses "New rule", fills name and action, picks
  a timing and type, and saves
- THEN the rule is persisted with a top-level `type`, an `action`, a `timing` and an
  integer `order`, AND it is selected in the "Add rule" dialog without a page reload,
  AND saving that dialog attaches it to the endpoint

#### Scenario: Closed vocabularies are offered as selects

@e2e tests/e2e/rule-editor-vocabularies.spec.ts
- WHEN the modal renders
- THEN `timing` offers exactly `before` and `after`, `action` offers the four request
  methods, and `type` offers the authorable action types — none of them as a text input

#### Scenario: A stored type with no option is preserved, not rewritten

@e2e tests/e2e/rule-stored-type.spec.ts
- GIVEN a rule whose `type` is one the picker does not list (e.g. `audit_trail`)
- WHEN the user opens the modal and saves without touching the Type field
- THEN the stored `type` is unchanged AND the select displays it rather than reading as
  unset

#### Scenario: Cancelling leaves nothing behind

@e2e tests/e2e/rule-editor-modal.spec.ts
- WHEN the user edits fields in the new-rule modal and cancels, then presses "New rule" again
- THEN the draft starts empty, carrying none of the abandoned edits, AND no rule was created

Notes: `modals/v2/RuleEditorModal.vue`, hosted by `modals/v2/AddEndpointRuleModal.vue`; option vocabularies in `views/Rule/ruleDraft.js`.

### Requirement: Conditions are authored visually or as raw JSON, and persisted as an object (REQ-RULEUI-007)

The conditions field SHALL offer the recursive `RuleConditionGroup` builder with a toggle
to a raw-JSON editor, on both the new-rule modal and the rule detail page. Raw text
SHALL be kept verbatim while typing and committed only when it parses; unparseable text
SHALL surface an error and block saving rather than silently persisting the last valid
tree. Conditions SHALL be persisted as a bare JsonLogic **object**, matching the `rule`
schema — distinct from the `synchronization` schema, which types the field as
`array<object>`.

#### Scenario: Raw JSON round-trips through the visual builder

@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the user pastes `{"and": [{"==": [{"var": "status"}, "active"]}, {">=": [{"var": "age"}, 18]}]}`
  into the raw editor and toggles to the visual builder
- THEN the builder renders an AND group with two leaves, AND toggling back shows
  equivalent JSON

#### Scenario: Invalid JSON blocks the save

@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the raw conditions editor holds text that does not parse
- THEN an error is shown AND the save action is unavailable

#### Scenario: Legacy condition shapes normalise on load

@e2e tests/e2e/rule-detail-editor.spec.ts
- GIVEN a rule whose stored `conditions` is a JSON string, a bare leaf object, or an
  array (all shapes the pre-manifest raw editor wrote)
- WHEN either editing surface loads it
- THEN it is coerced to an `and`/`or` group root so the builder never renders an
  inconsistent tree

#### Scenario: An empty condition set is stored as an empty object

@e2e tests/e2e/rule-detail-editor.spec.ts
- WHEN the user clears the conditions editor and saves
- THEN `conditions` is persisted as `{}`, not as an empty operator or an array

Notes: `normaliseConditions` / `serializeRuleConditions` in `views/Rule/ruleDraft.js`,
shared with `views/Synchronization/syncDraft.js` (which keeps its own array-shaped
serialiser).

### Requirement: The error response is configurable where the type is `error` (REQ-RULEUI-008)

When the selected action type is `error`, the modal SHALL expose the error response's HTTP
code, title, message and the "include JSON Logic results in errors array" switch, writing
them to `configuration.error.{code,name,message,includeJsonLogicResult}` and pre-filling
sensible defaults. The block SHALL NOT render for other types, and a rule of another type
SHALL NOT gain a `configuration.error` bag by passing through the modal.

#### Scenario: Error fields appear only for the error type

@e2e tests/e2e/rule-editor-vocabularies.spec.ts
- WHEN the user selects type `error`
- THEN the four error fields render, pre-filled
- AND WHEN the user selects any other type, they disappear

#### Scenario: A non-error rule gains no error configuration

@e2e tests/e2e/rule-detail-editor.spec.ts
- GIVEN a rule of type `mapping` with no `configuration.error`
- WHEN the user edits its name in the modal and saves
- THEN the persisted `configuration` still has no `error` key

#### Scenario: Sibling configuration keys survive an edit

@e2e tests/e2e/rule-detail-editor.spec.ts
- GIVEN a rule whose `configuration` holds keys for other action types (including
  `configuration.authentication.keys`, which carries live credentials per the rule
  lockdown overlay)
- WHEN the user edits any field in the modal and saves
- THEN every sibling key under `configuration` is preserved

Notes: `DEFAULT_ERROR_CONFIG` in `views/Rule/ruleDraft.js`.

### Requirement: The rule editor's save and cancel actions are translated (REQ-RULEUI-009)

The rule editor's Save and Cancel actions MUST render their labels through `t('integriq', ...)`, so a non-English locale shows the translated label. This holds on the rule detail page and in the rule editor modal that replaced the legacy `EditRule.vue`.

#### Scenario: A non-English locale shows translated Save and Cancel

@e2e tests/e2e/rule-editor-modal.spec.ts
- GIVEN a user whose Nextcloud language is Dutch
- WHEN the user opens a rule in the rule editor
- THEN the Save and Cancel buttons read `Opslaan` and `Annuleren`, not `Save` and `Cancel`

### Requirement: Icon-only remove buttons in the rule editor carry an accessible name (REQ-RULEUI-010)

Each icon-only remove button in the `extend_input` and `extend_external_input` property lists MUST carry a translated `aria-label`, so a screen reader announces what the button does, not merely "button".

#### Scenario: A screen reader announces the remove button's purpose

@e2e tests/e2e/rule-detail-editor.spec.ts
- GIVEN the rule editor shows an `extend_input` or `extend_external_input` form with property rows
- WHEN a screen reader reaches a row's remove button
- THEN the button's accessible name is `Remove row` (`Rij verwijderen` in Dutch), one per row
