# Tasks: office-document-intake-pane

Kind: code. Size S. Row dossiq `1.9` (REQ-CRS-25).

### Task 1: The office-document channel
- **spec_ref**: openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
- **files**: `lib/Intake/Adapter/OfficeDocumentAdapter.php`, `lib/Intake/IntakeBindings.php`
- [x] Implement
- [x] Test (`tests/Unit/Intake/Adapter/OfficeDocumentAdapterTest.php`, `tests/Unit/Intake/IntakeBindingsTest.php`)

### Task 2: The send call
- **spec_ref**: openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
- **files**: `lib/Controller/OfficeIntakeController.php`, `lib/Intake/OfficeDocumentIntake.php`, `appinfo/routes.php`, `lib/actions.seed.json` (`intake.document`), `openapi.json`
- [x] Implement
- [x] Test (`tests/Unit/Controller/OfficeAddinControllerTest.php`: routed, held, 401, 403, 400)

### Task 3: The manifest and the pane
- **spec_ref**: openspec/changes/office-document-intake-pane/specs/intake-channels/spec.md#requirement-a-word-or-excel-user-sends-the-open-document-to-intake-from-a-task-pane-req-odi-001
- **files**: `lib/Controller/OfficeAddinController.php`, `lib/Service/Office/OfficeDocumentAddinManifest.php`, `templates/office-pane.php`, `src/office/pane.js`, `webpack.config.js`, `css/outlook-pane.css`, `src/views/admin/OutlookAddinSettings.vue`, `l10n/en.json`, `l10n/nl.json`, `l10n/nl.js`, `docs/features/office-add-in.md`
- [x] Implement
- [x] Test (`tests/Unit/Controller/OfficeAddinControllerTest.php`: manifest shape and element order, stable id, frame ancestors; `tests/vitest/officePane.spec.js`)

### Task 4: The manual check
- [ ] Sideload the manifest in Word on the web and Excel on the web, sign in, send a document titled "Aanvraag ..." with a matching rule and one without, and record both outcomes in the PR. Like the Outlook check (messaging-intake-routing-rules task 6), this is Ruben's: it needs a Microsoft 365 tenant.

## Verification

- PHPUnit for the touched classes, vitest for the pane, `npm run lint`, `npm run test:l10n`, `npm run check:l10n-js`.
