---
status: done
---

# mapping-editor-ui Specification

## Purpose
Provides the mapping editor frontend for Integriq. Users create and edit a mapping in a wide three-column modal from the Mappings index, or open its detail page, to edit its title, description, pass-through flag, and its mapping, cast, and unset rule collections with create/edit/delete, reordering, and duplicate-key validation. Users can run a mapping test against the backend with a JSON input object and target schema, render the transformed result, and save that result as an OpenRegister object in a chosen register.


## Requirements
### Requirement: Mapping detail page load, edit, and persistence (REQ-MAPUI-001)

The mapping detail page SHALL resolve the active mapping from the object store,
expose its title/description/pass-through flag, render derived rule collections
(mapping, cast, unset), surface load errors, and persist field/rule patches back
through the store. It registers the object type on creation and reloads on id change.

#### Scenario: Detail page loads a mapping
@e2e tests/e2e/mapping-detail-editor.spec.ts
- WHEN the page mounts with a mapping id
- THEN `ensureRegistered` registers the object type and the mapping is fetched into the store
- @e2e exclude covered by `tests/vitest/mappingDetailPage.spec.js` 'registers the type, fetches the mapping and subscribes to it' (vitest); component behaviour with no separate browser surface

#### Scenario: A field or rule change is persisted
@e2e tests/e2e/mapping-detail-editor.spec.ts
- WHEN the user toggles pass-through or edits rules
- THEN `persistPatch` writes the patch to the store and the derived collections update
- @e2e exclude partly covered by `tests/vitest/mappingDetailPage.spec.js` 'coerces the pass-through switch to a boolean' and 'disables the controls while a save is running' (vitest); the pass-through save is asserted, a rule edit patch is covered through the rules editor tests

#### Scenario: Load failure surfaces a message
@e2e tests/e2e/mapping-detail-editor.spec.ts
- WHEN the fetch fails
- THEN `loadError`/`errorMessage` expose the failure and `reload` re-issues the fetch

- @e2e exclude covered by `tests/vitest/mappingDetailPage.spec.js` 'reports a load error with its message or a fallback' and `tests/vitest/mappingDetailPage.spec.js` 'wires retry to a refetch' (vitest); component behaviour with no separate browser surface
Notes: `MappingDetailPage.vue` (30 methods/computeds/watchers/lifecycle).

### Requirement: Mapping / cast / unset rule editing (REQ-MAPUI-002)

The rule editor SHALL render mapping, cast, and unset rules as tabbed, reorderable
row lists, support create/edit/delete per kind, prevent duplicate keys, and commit
changes (key rename, value change, reorder) back to the parent as updated rule maps.

#### Scenario: Creating a rule
@e2e tests/e2e/mapping-detail-editor.spec.ts
- WHEN the user invokes `openCreate(kind)` and submits the dialog
- THEN `commitMapping`/`commitCast`/`commitUnset` adds the new rule and emits the updated collection
- @e2e exclude covered by `tests/vitest/mappingRulesEditorDialog.spec.js` 'appends a created mapping rule and closes' and `tests/vitest/mappingRulesEditorDialog.spec.js` 'renames and creates cast rules' and `tests/vitest/mappingRulesEditorDialog.spec.js` 'appends a new unset entry and drops a duplicate' (vitest); component behaviour with no separate browser surface

#### Scenario: Reordering rules
@e2e tests/e2e/mapping-detail-editor.spec.ts
- WHEN the user reorders rows or invokes `moveRow`
- THEN the rule order is updated and emitted to the parent
- @e2e exclude covered by `tests/vitest/mappingRulesTablesGolden.spec.js` 'arrow keys move rows as recorded' and `tests/vitest/mappingRulesTablesGolden.spec.js` 'a drag end commits the dragged order as recorded' (vitest); component behaviour with no separate browser surface

#### Scenario: Deleting a rule
@e2e tests/e2e/mapping-detail-editor.spec.ts
- WHEN the user invokes `deleteRule`/`deleteUnset`
- THEN the rule is removed and the updated collection is emitted

- @e2e exclude covered by `tests/vitest/mappingRulesTablesGolden.spec.js` 'row buttons edit and delete as recorded' (vitest); component behaviour with no separate browser surface
Notes: `MappingRulesEditor.vue` (19).

### Requirement: Edit-mapping-rule dialog with validation (REQ-MAPUI-003)

The edit-rule dialog SHALL adapt its fields to the rule kind (mapping/cast/unset),
offer cast-type options, validate the property key (required, no duplicate), compute
contextual title/labels/placeholders/help, and emit a submit payload only when valid.

#### Scenario: Submit guarded by validation
@e2e tests/e2e/mapping-detail-editor.spec.ts
- WHEN the property key is empty or duplicates an existing key
- THEN `canSubmit` is false and `propertyError` describes the problem

#### Scenario: Cast type selection
@e2e tests/e2e/mapping-detail-editor.spec.ts
- WHEN the user picks a cast type via `onCastTypeInput`
- THEN the selected cast value is recorded for the submit payload

Notes: `EditMappingRuleDialog.vue` (12).

### Requirement: Test-mapping execution and result rendering (REQ-MAPUI-004)

The test-mapping surface SHALL collect an input object (validating JSON), let the
user select a mapping and target schema, run the mapping test against the backend,
and render the transformed result. It loads mappings/schemas on open, guards the run
when inputs are incomplete, and surfaces validation errors.

#### Scenario: Running a mapping test
@e2e tests/e2e/mapping-detail-editor.spec.ts
- WHEN the user supplies a valid input object and selects a mapping, then runs the test
- THEN `testMapping`/`runTest` posts to the backend and the result panel renders the output
- @e2e exclude covered by `tests/vitest/mappingResultPanel.spec.js` 'sends input and mapping, without validation when no schema is picked' and `tests/vitest/mappingResultPanel.spec.js` 'records the result, validity, errors and the schema validated against' (vitest); component behaviour with no separate browser surface

#### Scenario: Invalid input JSON blocks the test
@e2e tests/e2e/mapping-detail-editor.spec.ts
- WHEN the input object is not valid JSON
- THEN `validJson` reports the error and the test is not run

- @e2e exclude covered by `tests/vitest/mappingResultPanel.spec.js` 'returns null and emits the parse message for invalid JSON' (vitest); component behaviour with no separate browser surface
Notes: `components/mapping/MappingResultPanel.vue` (`run`, `parseInput`, `fetchSchemas`),
`v2/TestMappingModal.vue`. The legacy `TestMapping.vue` tree that previously carried
this was deleted once the panel absorbed it.

### Requirement: Persist a mapped result as an OpenRegister object (REQ-MAPUI-005)

The result panel SHALL let the user pick a target register and a schema and save the
transformed mapping output as an OpenRegister object. Save SHALL stay disabled until
both are chosen: `MappingsController::saveObject()` defaults `schema` to `'mapping'`,
so a register-only save would file the payload as a mapping object.

#### Scenario: Saving the mapped result
@e2e tests/e2e/mapping-detail-editor.spec.ts
- WHEN the user selects a register and a schema and invokes save
- THEN `saveResult` persists the transformed payload as a new object in the chosen register
- @e2e exclude covered by `tests/vitest/mappingResultPanel.spec.js` 'posts the result to the chosen register and schema and confirms' (vitest); component behaviour with no separate browser surface

#### Scenario: Save is unavailable without a schema
@e2e tests/e2e/mapping-detail-editor.spec.ts
- WHEN a register is selected but no validation schema is
- THEN `canSaveResult` is false and the save button stays disabled

- @e2e exclude covered by `tests/vitest/mappingResultPanelTemplate.spec.js` 'hints at the missing schema once a register is picked' (vitest); component behaviour with no separate browser surface
Notes: `components/mapping/MappingResultPanel.vue` `fetchRegisters` + `saveResult`.
Reachable from all three mapping surfaces (editor modal, detail page, test modal),
where previously it lived only in the unmounted legacy `TestMappingResult.vue`.

### Requirement: Wide create/edit mapping modal (REQ-MAPUI-006)

The Mappings index SHALL offer a three-column create/edit modal — test input, general
fields plus the transformation-rule tabs, and the live output — replacing the generic
two-field form dialog. It is mounted through CnIndexPage's `form-dialog` slot, declared
in the manifest as `pages[Mappings].slots["form-dialog"]`.

All edits SHALL be held in a local draft and persisted only on save, so a mapping can be
built complete — rules included — before it first exists.

#### Scenario: Creating a mapping with rules in one pass
- WHEN the user opens Add, fills in a name, adds mapping rules and saves
- THEN a single `saveObject` call creates the mapping with its rules
- @e2e exclude covered by `tests/vitest/editorModalsGolden.spec.js::creates a new mapping together with its rules through one confirm` (vitest); in create mode, naming the mapping, adding two rules and pressing save calls the host's confirm binding (CnIndexPage's single saveObject) exactly once with the name and both rules and no id

#### Scenario: Cancelling discards rule edits
@e2e tests/e2e/mapping-editor-draft.spec.ts
- WHEN the user edits rules on an existing mapping and cancels
- THEN nothing is persisted and the stored mapping is unchanged

#### Scenario: Live output follows the draft
@e2e tests/e2e/mapping-editor-draft.spec.ts
- WHEN the user edits the test input or a rule
- THEN the output pane re-runs against the draft, not the last-saved mapping

Notes: `modals/v2/MappingEditorModal.vue`, `views/wrappers/MappingRulesEditor.vue`
`showOptionsTab` + `update-pass-through`.

