## MODIFIED Requirements

### Requirement: The leaf surface is declared in the register and the manifest, and is exactly four leaves on two schemas (REQ-OCL-001)

Integriq's integration-leaf surface SHALL consist solely of `configuration.linkedTypes` declarations in the register plus manifest integration widgets in `src/manifest.json`, and SHALL be exactly: `source` → `["files", "deck", "talk"]` with three widgets on SourceDetail (`src-files` "Supplier documents", `src-deck` "Incident follow-ups", `src-talk` "Incident war-room"); `synchronization` → `["calendar"]` with no manifest widget (surfaced via the shared object sidebar, because SynchronizationDetail is a `type: "custom"` page the manifest cannot reach). No other schema SHALL carry `linkedTypes`, Integriq SHALL NOT implement an `IntegrationProvider`, and every declared id MUST be one of the ids OpenRegister's provider registry knows. OpenRegister does not fail the import on an unknown id: since its per-key configuration isolation (OpenRegister #419) `Schema::setConfiguration()` keeps the known ids, drops the unknown one and records `linkedTypes` for the import warning. Integriq's own unit suite is therefore what stops an invalid id from shipping: it pins the exact leaf lists, so any other id fails it.

The declaration SHALL be written as `configuration.linkedTypes` and SHALL carry a schema `version` newer than the stored one. Both are load-bearing and both fail silently: `Schema::hydrate()` folds only `x-openregister-*` and `x-schema-org` into `configuration`, so a top-level `linkedTypes` is dispatched to a setter that does not exist and swallowed by hydrate's own catch; and `ImportHandler::schemaContentDiffers()` compares only `properties`, `required`, `authorization` and `x-openregister-*` annotations, so a configuration-only change is invisible to it and the stored schema is left untouched.

#### Scenario: the register declares files, deck and talk on source and calendar on synchronization

- GIVEN the register has been imported on a running instance
- WHEN the stored schemas are read back through OpenRegister's schema API
- THEN `source` carries exactly `["deck", "files", "talk"]` in `configuration.linkedTypes`
- AND `synchronization` carries exactly `["calendar"]`
- AND no other Integriq schema carries any
- @e2e integration-leaves::the-register-declares-files-deck-and-talk-on-source-and-calendar-on-synchronization

#### Scenario: an invalid leaf id cannot ship

- GIVEN a `linkedTypes` value in the register or a `register.d/` fragment naming an id outside the declared surface
- WHEN the unit suite runs
- THEN it fails, naming the schema whose leaves differ and showing the unknown id
- AND OpenRegister, were the id imported, would keep the known ids and drop only the unknown one with an import warning rather than fail the import
- @e2e exclude covered by `tests/Unit/Settings/LeafDeclarationTest.php::testTheRegisterDeclaresFilesDeckTalkOnSourceAndCalendarOnSynchronization` and `tests/Unit/Settings/LeafDeclarationTest.php::testNoOtherSchemaCarriesALeaf` (phpunit); register content check with no browser surface. The OpenRegister half is OpenRegister's `SchemaLinkedTypesTest::testUnknownLinkedTypeLeavesTheKnownOnes`
