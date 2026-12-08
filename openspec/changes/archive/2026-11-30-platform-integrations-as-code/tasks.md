# Tasks: platform-integrations-as-code

Kind: code. Matrix rows `integriq:plt-cli` and `integriq:plt-git`.

### Task 1: List, run and test commands
- **spec_ref**: openspec/changes/platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-sources-synchronizations-and-jobs-can-be-listed-run-and-tested-with-occ-req-iac-001
- **files**: `lib/Command/SourceList.php`, `lib/Command/SourceTest.php`, `lib/Command/SynchronizationList.php`, `lib/Command/SynchronizationRun.php`, `lib/Command/JobList.php`, `lib/Command/JobRun.php`, `appinfo/info.xml`
- **acceptance_criteria**:
  - GIVEN a slug or a uuid WHEN a command runs THEN it resolves the object either way
  - GIVEN a failed test WHEN the command ends THEN it exits with 1
  - GIVEN an unknown object WHEN the command runs THEN it exits with 2
  - GIVEN `--test` on a synchronization WHEN it runs THEN no object is written
- [x] Implement
- [x] Test (PHPUnit per command with Symfony's CommandTester and mocked services)
      `lib/Command/Integration/`: the six commands over a shared `IntegrationCommand` base (`--output=plain|json`, exit 0, 1 failed, 2 not found) and `IntegrationObjectLookup` (uuid first, else the one object with that slug; a slug two objects share resolves to nothing rather than to a guess). Each calls the screen action's service: `SourceTestServiceInterface::run()`, `SynchronizationServiceInterface::synchronize()` with `isTest` for `--test`, `JobServiceInterface::executeJob()`. The deletion-ratio override is not offered on the command line. Tests: `tests/Unit/Command/Integration/` (15).

### Task 2: Directory codec and export command
- **spec_ref**: openspec/changes/platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-configuration-exports-to-a-directory-of-stable-files-req-iac-002
- **files**: `lib/Command/Integration/ConfigurationDirectoryCodec.php`, `lib/Command/ConfigExport.php`, `appinfo/info.xml`
- **acceptance_criteria**:
  - GIVEN an unchanged configuration WHEN exported twice THEN the files are identical
  - GIVEN an edited mapping WHEN exported THEN only its file differs
  - GIVEN an inline password WHEN exported THEN it is redacted
- [x] Implement
- [x] Test (PHPUnit on the codec; integration test exporting into a temporary directory under the test's own work dir)
      `lib/Command/Integration/ConfigurationDirectoryCodec.php` (split, join, writeDirectory, readDirectory) and `lib/Command/Integration/ConfigExport.php` (exit 0 written, 1 failed, 2 nothing to export; warns per entity without a slug). The codec takes both shapes of the export (grouped lists and slug-keyed maps), redacts through `SecretRedactorInterface::redactConfiguration()` (bound to `SensitiveFieldRegistry`) on top of the handlers' own redaction, keeps `credentialRef`, and refuses two entities on one file. Tests: `tests/Unit/Command/Integration/ConfigurationDirectoryCodecTest.php` (10, writes into a temporary directory) and the export half of `tests/Unit/Command/Integration/ConfigCommandsTest.php`.

### Task 3: Import command with preview and confirmation
- **spec_ref**: openspec/changes/platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-a-directory-imports-with-a-preview-and-only-when-confirmed-req-iac-003
- **files**: `lib/Command/ConfigImport.php`, `lib/Command/Integration/ConfigurationDirectoryCodec.php`
- **acceptance_criteria**:
  - GIVEN a directory WHEN imported without `--confirm` THEN the preview prints and nothing is written
  - GIVEN `--confirm` WHEN imported THEN `importConfiguration()` runs and the result prints
- [x] Implement
- [x] Test (integration test against OpenRegister)
      Live 30 Nov 2026 (help-integriq-1), two sandbox instances on one host, both Nextcloud 34.0.6 on MariaDB with OpenRegister main and integriq development 9ba49ac6: a seeded one (a source, a mapping and a synchronization tagged `configurations: ["iac-demo"]`, created over the OpenRegister objects API) and a freshly installed clean one. `ConfigurationRoundTripTest` with `INTEGRIQ_IAC_SOURCE_OCC="php <seeded>/occ"`, `INTEGRIQ_IAC_TARGET_OCC="php <clean>/occ"`, `INTEGRIQ_IAC_CONFIGURATION` and `INTEGRIQ_IAC_TARGET_CONFIGURATION` `iac-demo`, `INTEGRIQ_IAC_USER=admin`: OK (2 tests, 25 assertions, nothing skipped), and again OK on a second freshly installed target. A run against a target that already holds the configuration fails the clean-instance precondition, as it should. The target's own export after the confirmed import is byte-identical to the source's (4 files).
      `lib/Command/Integration/ConfigImport.php`: reads the directory (only files the index lists, only at `<component>/<name>.json`), prints `ConfigurationImportPreviewServiceInterface::preview()` and writes nothing without `--confirm`; with it calls `ConfigurationServiceInterface::importConfiguration()`, the screen's path. Covered by PHPUnit with CommandTester and mocked services (`ConfigCommandsTest`, import half); the integration test against a live OpenRegister is `tests/Integration/ConfigurationRoundTripTest.php::testAPreviewOnTheCleanInstanceWritesNothing` (preview on a clean instance, then the configuration is still absent there); it self-skips without two instances, so it is left unchecked until a run with them.
      30 Nov 2026, after the 29 Nov decision (option a; the live run imported as Anonymous): `--user=<uid>` is required, and the preview and the import run as that user through OpenRegister `ObjectService::runAs()`, so that user's RBAC applies; no system context, no RBAC switch. A missing or unknown uid exits 1 before anything is read (`ConfigCommandsTest::testImportWithoutAKnownUserIsRefusedBeforeAnythingRuns`, `testThePreviewAndTheImportRunAsTheNamedUser`). The round-trip test passes `--user=$INTEGRIQ_IAC_USER`. Still unchecked: the two-instance run.

### Task 4: Round-trip test and docs
- **spec_ref**: openspec/changes/platform-integrations-as-code/specs/integrations-as-code/spec.md#requirement-export-and-import-round-trip-without-drift-req-iac-004
- **files**: `tests/Integration/ConfigurationRoundTripTest.php`, `docs/` page on keeping a configuration in git
- **acceptance_criteria**:
  - GIVEN a seeded configuration WHEN exported, imported into a clean register and exported again THEN the directories are identical
  - GIVEN the docs page WHEN read THEN it shows the export, commit, review and confirmed import steps
- [x] Implement
- [x] Test (the integration test; docs build)
      The integration test: see task 3, the same live run. Docs build, 30 Nov 2026: the docs' own `ci` script (`npm ci --legacy-peer-deps && npm run build`) green, all 10 AI-baseline checks pass, `/docs/administrators/configuration-in-git/` built and in the sitemap.
      `tests/Integration/ConfigurationRoundTripTest.php` drives the real `occ` commands of a seeded and a clean instance (`INTEGRIQ_IAC_SOURCE_OCC`, `INTEGRIQ_IAC_TARGET_OCC`, `INTEGRIQ_IAC_CONFIGURATION`, `INTEGRIQ_IAC_TARGET_CONFIGURATION`, `INTEGRIQ_IAC_WORKDIR`): two exports of the source are identical, a preview writes nothing, a confirmed import exports on the target to the same files (the index's `configuration` id is the one field allowed to differ). It self-skips when those are not set; its plumbing was checked against stand-in occ scripts (passes, and fails on a drifted file). Docs page written: `docs/administrators/configuration-in-git.md` (export, commit, review, preview, confirmed import), linked from `docs/SUMMARY.md`. The codec half of the round trip (split, join, split gives the same files) is asserted in `ConfigurationDirectoryCodecTest::testJoinGivesTheImportDocument`. Left unchecked: running the integration test needs a seeded instance and a clean one, and the docs build was not run here.

## Verification

- `openspec validate platform-integrations-as-code --type change --strict`
- `composer check:strict` once before push, then `npm run lint`
- A manual export, commit, import with preview and confirmed import on a second local instance
