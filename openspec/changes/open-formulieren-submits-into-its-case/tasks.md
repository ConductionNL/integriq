# Tasks: open-formulieren-submits-into-its-case

- [x] 1.1 Mapping save calls OpenRegister's validator; activation blocked on findings
  - Files: lib/Service/OpenFormulieren/FormFieldMapper.php, mapping controller
- [x] 1.2 `OpenFormulierenController::inbound` calls `FormSubmitService` with idempotency key and `externalReference`; 201 or 422
  - Files: lib/Controller/OpenFormulierenController.php, lib/Service/OpenFormulierenIntakeService.php
  - Test: unit tests for 201, 422 and the idempotent repeat; a control asserting no staging object is written
- [x] 1.3 Audit log of payload hash, time and outcome
- [ ] 1.4 `occ integriq:openformulieren:drain`; remove the staging schema and `handoff()` path at zero pending
  - Drain built (`OpenFormulierenDrain`, `SubmissionDrain`); the removal waits for a drain that reports zero pending on the live instances.
  - 7 Dec 2026, laptop demo host (localhost-1; Ruben's 7 Dec decision: the laptop counts as the demo host; NC 34.0.0 + PostgreSQL 16, OpenRegister main 9b45fde8, integriq development 3d535c8, zuiddrecht example set): `occ integriq:openformulieren:drain` reports 'Dry run: 0 submission(s) wait for a case'. Zero pending; the removal is handed back to a cloud lane.
  - 7 Dec 2026 (helper-filinq-1, overflow, development c7c643f): the removal itself is mapped (the `openformulieren_submission` schema in both registers, `OpenFormulierenIntakeService::ingest()/getSubmission()/handoff()` and their helpers, the `status` and `handoff` routes and controller actions, `SubmissionDrain` with `occ integriq:openformulieren:drain`, their tests), but one choice is not a removal: the connection's rights pre-check (`OpenFormulierenConnection::profile()`, `REQUIRED_ACTIONS` create/update on `SCHEMA_SUBMISSION`, read by the settings section and `missingRights()`) and the intake groups (`IntakeGroups`, `ProvisionIntakeGroups`) are defined on the staging schema. Once it goes, the account's rights must be checked against something else: (a) create on each active mapping's destination schema, (b) no pre-check, the write refuses at submit time (422/403 to Open Formulieren), or (c) a schema-free check of the account alone. Queued as a QUESTION; the removal follows the answer.
- [x] 1.5 DSO mapping check at save time
  - `DsoActivityMappingGuardListener` is that check (decided 29 Nov 2026, FINISH-ORDER DECISIONS, option (a)): it runs on OpenRegister's own create and update path for every `dso_activity_mapping` row, refusing a row without an imowId or activityId and an active row whose imowId another active row has. No new behaviour.
  - Test: PHPUnit `DsoActivityMappingGuardListenerTest::testTheSaveTimeCheckRefusesOnCreateAndUpdate` pins both refusals on create and on update.
- [x] 2.1 `composer check:strict`, `npm run lint`, `openspec validate open-formulieren-submits-into-its-case --strict`
  - 2026-11-29 (help-integriq-1, integriq#4167): `COMPOSER_PROCESS_TIMEOUT=0 composer check:strict` exit 0 (PHPUnit Tests: 11361, Skipped: 8, no failures; phpcs warnings only); `npm run lint` exit 0 (warnings only); `openspec validate --type change --strict` (OpenSpec 2.1.1) valid after moving the spec's header text into proposal.md.
