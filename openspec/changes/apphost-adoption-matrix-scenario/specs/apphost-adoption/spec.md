## MODIFIED Requirements

### Requirement: Action-Authorization Matrix Repair Step as AppHost Stub

Integriq's ADR-023 action-matrix seeding repair step (`Repair\InitializeActions`) SHALL be a one-line app-namespace subclass of the AppHost `GenericInitializeActions` generic, reading/writing the same `actions` `IAppConfig` key (under the `openconnector` app id) that the still-bespoke `ActionAuthService` enforces against, and the repair steps (`InitializeRegister` and `InitializeActions`, both referenced from `appinfo/info.xml` `<repair-steps><post-migration>`) SHALL run on install and upgrade — fixing the pre-existing defect where they were wired nowhere and never ran.

#### Scenario: Repair steps run on install

- **GIVEN** a clean install of integriq (or `occ maintenance:repair` on an existing instance)
- **WHEN** the app's repair steps execute
- **THEN** the `openconnector` register and its schemas MUST be imported (via the bespoke `InitializeRegister`) and the seed actions MUST be present (via the AppHost-generic `InitializeActions`)
- @e2e exclude backend install-time repair behaviour — verified via occ maintenance:repair in CI, no UI surface

#### Scenario: Admin-customised action matrix survives upgrade

- **GIVEN** an admin has customised the action-authorization matrix (non-empty)
- **WHEN** `InitializeActions` runs again on a subsequent upgrade
- **THEN** every entry the stored matrix already has MUST be kept unchanged, whether the admin narrowed it to a group or to admin-only
- **AND** seeded actions the stored matrix lacks MUST be added
- @e2e exclude covered by openregister `tests/Unit/AppHost/Repair/GenericInitializeActionsTest.php::testAnEntryAlreadyStoredIsNeverOverwritten` and `::testAnExistingMatrixGainsASeededActionItLacks` (phpunit, in OpenRegister, where the generic step lives): a stored entry is never overwritten by the seed, and a seeded action the matrix lacks is added; backend upgrade behaviour with no browser surface
