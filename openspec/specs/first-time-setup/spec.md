# first-time-setup Specification

## Purpose
The first-time setup wizard gets a new install to a working state. This spec covers the dataset step: the admin picks a demo dataset from cards and loads it in the same step, and the setup status reports every step the manifest declares.

## Requirements

### Requirement: Each example data card loads itself

The `demo-data` setup step MUST be a cards choice step with `loadAction: load-demo-data`. The setup wizard MUST NOT carry a separate run-action step that loads the picked dataset.

#### Scenario: The operator loads a dataset from its card

- GIVEN the setup wizard shows the example data cards
- WHEN the operator presses Load on a card
- THEN the wizard posts `{ "dataset": <card value> }` to `/api/setup/action/load-demo-data`
- AND the server loads that dataset
- AND the server records the dataset as the pick only after the load succeeds
- @e2e exclude covered by `tests/Unit/Controller/SetupControllerTest.php::testTheCardPostsItsDatasetAndTheLoadRecordsTheChoice` (phpunit); a posted {dataset: demo} loads that dataset and records demo_dataset and the decision only after the load succeeded

#### Scenario: An unknown dataset is refused

- GIVEN a dataset id that no card offers
- WHEN it is posted to `/api/setup/action/load-demo-data`
- THEN the server answers 400 with `success: false`
- AND nothing is loaded or stored
- @e2e tests/e2e/spec-coverage/demo-data-setup-step.spec.ts
- @e2e exclude covered by `tests/Unit/Controller/SetupControllerTest.php::testAnUnknownPostedDatasetIsRefusedAndNothingLoads` (phpunit); an unknown posted dataset answers 400 with success false, installs nothing and stores nothing

#### Scenario: A call without a body keeps working

- GIVEN a dataset was stored through `/api/setup/config`
- WHEN `/api/setup/action/load-demo-data` is called without a body
- THEN the stored dataset is loaded
- @e2e tests/e2e/spec-coverage/demo-data-setup-step.spec.ts
- @e2e exclude covered by `tests/Unit/Controller/SetupControllerTest.php::testLoadReportsHowMuchLanded` (phpunit); with demo stored and no posted dataset the stored set is loaded and its count reported

#### Scenario: A failed load leaves the step open

- GIVEN the load of the posted dataset fails
- WHEN the server answers
- THEN the answer carries `success: false`
- AND no pick or decision is stored
- @e2e exclude covered by `tests/Unit/Controller/SetupControllerTest.php::testAFailedCardLoadStoresNothing` (phpunit); a load that throws answers success false and stores no pick or decision

### Requirement: Setup status reports every manifest step

`GET /api/setup/status` MUST report a `done` state for every step id in `manifest.setup.steps`.

#### Scenario: The status ids match the manifest

- GIVEN the Integriq manifest
- WHEN an administrator reads `/api/setup/status`
- THEN `steps` holds an entry for every manifest step id
- AND the retired load step is not reported
- @e2e tests/e2e/spec-coverage/demo-data-setup-step.spec.ts
- @e2e exclude covered by `tests/Unit/Controller/SetupControllerTest.php::testStatusReportsEveryManifestStepId` (phpunit); status steps equal the manifest's setup step ids exactly, so a retired step is not reported

### Requirement: The page carries the setup status for an administrator

The integriq page MUST carry, for an administrator, the document `GET /api/setup/status` answers as the `setup_status` initial state, so the shell does not request it during the page load. For anyone else the page MUST carry no `setup_status`, so the shell asks the endpoint and its own access check applies.

#### Scenario: An administrator's page carries the status

- GIVEN an administrator opens the integriq page
- WHEN the page renders
- THEN its initial state holds `setup_status` equal to the `/api/setup/status` document
- @e2e exclude covered by SetupStatusInitialStateListenerTest::testAnAdministratorsPageCarriesTheStatus (phpunit)

#### Scenario: A user's page carries no status

- GIVEN a signed-in user who is not an administrator opens the integriq page
- WHEN the page renders
- THEN its initial state holds no `setup_status`
- @e2e exclude covered by SetupStatusInitialStateListenerTest::testAUsersPageCarriesNoStatus (phpunit)
