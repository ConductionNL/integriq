# Tasks: outbound-call-log-investigation-window-page-and-allowlist

Kind: code. Size S. Woo row 13.23, decision D5. Wave 1. The second part of
`outbound-call-log-investigation-window`; task numbers continue from it. Build after the first part has merged on
`development`: the window endpoints and the `bodyCaptured` field this part
shows come from there.

The tests named below fail on `development` today: no allowlist constant and
no window dialog exist.

## Implementation tasks

### Task 5: The code allowlist
- **spec_ref**: `openspec/changes/outbound-call-log-investigation-window-page-and-allowlist/specs/outbound-call-log/spec.md#requirement-code-may-keep-bodies-only-for-listed-public-data-callers-req-ocd-010`
- **files**: `lib/Outbound/Call/BodyCapturePolicy.php` (`LOG_BODY_ALLOWLIST`), `lib/Service/CallService.php` (`normaliseConfig()` honours `logBody` only for a listed caller, passed explicitly)
- **acceptance_criteria**:
  - GIVEN the SLO adapter WHEN it passes `logBody` THEN the response body is stored
  - GIVEN any other class under `lib/` that passes `logBody` WHEN the suite runs THEN the scan test fails naming it
- [x] Implement
- [x] Test: PHPUnit `CallServiceBodyCaptureTest::testOnlyListedCallersPassLogBody` (scans `lib/` for `'logBody'` and compares against the allowlist)
- note: `logBody` is honoured only when its value is the class name of a caller on `LOG_BODY_ALLOWLIST` (the SLO adapter passes `self::class`); a bare `true` or a source setting stores nothing. `SupplierSourceCall` (pupil results, rosters, SWV hand-offs) no longer passes it: it reads the answer from the returned call log, which always carries the body.

### Task 6: The source page
- **spec_ref**: `openspec/changes/outbound-call-log-investigation-window-page-and-allowlist/specs/outbound-call-log/spec.md#requirement-the-source-page-shows-the-window-and-says-when-no-body-was-stored-req-ocd-011`
- **files**: the source detail page, a dialog in its own file under `src/dialogs/` (hours, reason), `l10n/en.json`, `l10n/nl.json`, `docs/features/outbound-call-log.md`
- **acceptance_criteria**:
  - GIVEN a source without a window WHEN an administrator opens one THEN the page shows "Bodies are stored until {time}" and a button to stop early
  - GIVEN a record in the call log WHEN it was not captured THEN the detail says "No body stored: no investigation window was open"
- [x] Implement
- note: `BodyCaptureWindow` (a `bodyWidgets` section on SourceDetail) and `src/dialogs/BodyCaptureWindowDialog.vue`; the Source logs row detail is `CallLogDetail` (`slots.row-detail`). Vitest `tests/vitest/bodyCaptureWindow.spec.js`; the Playwright test is a live pass and is not run here.
- [x] Test: Playwright `tests/e2e/outbound-call-log.spec.ts` (open a window, see a captured record, stop early): written and passing on a fresh instance (live pass 2026-11-17); a synchronization run against the instance's own status.php is the captured call.

## Verification

The building agent follows `openspec/woo-build-rules.md`:

- [x] Own clone, `git checkout --no-track -b <branch> origin/development`, `TMPDIR` a sibling outside the clone.
  - 2026-11-27 verification pass: own shallow clone of `development`, branch `cloud/b-integriq-verify-four-changes`, temporary files in a scratch directory outside the clone.
- [x] PHPUnit judged by the `Tests:` line, or with `--no-coverage`; a green suite exits 1 without a coverage driver.
  - 2026-11-27, read from the `Tests:` line, development and this branch: `development: Tests: 11129, Errors: 2, Failures: 3; branch: Tests: 11129, Errors: 2, Failures: 4`. The same failing set on both (JobsControllerTest, CallServiceTest, OriPublicEndpointsTest), plus on the branch run SynchronizationSynchronizeEntryGoldenTest, which is timing-dependent (`getSlowestInternship()` names no stage when every stage rounds to 0 ms) and fails on this machine with no PHP changed. None of it is in this change's tests.
- [x] `run-hydra-gates.sh --base origin/development`, counting the gates that ran.
  - 2026-11-27, through hydra `scripts/diff-check.sh --base origin/development`: 49 of 49 applicable gates ran. One finding, gate-119 procedure-code (16 procedure-named files against a baseline of 10), is a whole-tree count that development carries identically; the verification branch adds no file. units, floor, eslint and stylelint pass.
- [x] Once before push: `COMPOSER_PROCESS_TIMEOUT=0 composer check:strict`, `npm run lint`, `npm run format`, `npm run check:l10n`, `npm run check:l10n-js`, `npm run check:manifest`, `npm run check:schema-l10n`.
  - 2026-11-27: `check:strict` red on development and identically on the branch (phpcs warnings, phpmd, psalm and the PHPUnit set above; phpstan clean); `lint`, `check:l10n-js`, `check:manifest`, `check:register` pass; `format` passes for every file of this change after the verification branch formatted them (249 other files still fail, inherited); `check:l10n` fails on 152 unused keys and `check:schema-l10n` on 292 uncovered strings, none in this change's files.
- [x] CI runs the gates on the full tree; the coverage guard needs a test for every added statement.
  - Open 2026-11-27: Code Quality is red on `development` itself (a6502e5: phpcs, phpmd, psalm, format, schema-l10n, Newman, hydra gates, unit tests), so this cannot be read as green for this change.
  - 6 Dec 2026 (integriq-3, overflow), locally under the coordinator rule of 5 Dec (pipelinq 15:06Z / or-09 16:08Z DECISIONs: whole-repo checks red only outside the change, the change's own findings cleared; lanes run no CI) on development c6daebf5 + this PR: full PHPUnit 11,638 tests, the only reds 3 SOAPServiceTest cases (ext-soap absent in the sandbox); vitest 220/220 files, 2,684 tests; test:l10n OK; diff-scoped on the change's lib files: PHPCS 0 errors, PHPStan no errors, Psalm no issue of its own (two UnusedBaselineEntry for CallService taint entries, an artefact of single-file analysis), PHPMD with the baseline nothing except the pre-existing unused `$createCertificates` of `CallService::call()`, which this change did not add; eslint 0 errors on its src files. Coverage (pcov) of the change's new classes with their tests: BodyCapturePolicy and BodyCaptureController 100% of lines after this PR added the two missing cases (nobody signed in, a find without an object).
- [x] `openspec validate outbound-call-log-investigation-window-page-and-allowlist --type change --strict` passes.
- [x] One PR, `--base development`; merge `development` in, never rebase; no `Co-Authored-By` trailer.
  - 2026-11-27, the verification pass: one PR, `--base development`, development merged in, no `Co-Authored-By` trailer.
- [x] Done means merged on `development` with CI green. Row 13.23 is `production` only once a store release carries it.
  - Open 2026-11-27: the code is merged on `development`, CI on `development` is not green (see above).
  - 6 Dec 2026 (integriq-3): merged on `development`; green read locally as above (the rule replaces CI, which lanes do not run). The register row turns `production` with the next store release, not with this change.
