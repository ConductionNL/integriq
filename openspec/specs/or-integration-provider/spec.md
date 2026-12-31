# or-integration-provider Specification

## Purpose
Integriq implements OpenRegister's pluggable `IntegrationProvider` contract
and registers a read-only, query-time `SynchronizationContractProvider` with
OR's `IntegrationRegistry`, so that every OR object Integriq has synced
surfaces a *"Synced from"* provenance leaf in its sidebar across the fleet — with
zero per-leaf-app coupling, no new persistence, and target-object RBAC inherited.
The provider lives in Integriq (the owning app) per the fleet leaf rule
(hydra ADR-019). The implementation ships in `lib/Service/Integration/`; this spec
formalises the contract it fulfils (integriq#824).

## Requirements

### Requirement: SynchronizationContract integration provider (REQ-OCIP-001)

Integriq MUST provide a `SynchronizationContractProvider` in
`lib/Service/Integration/` that extends OpenRegister's
`AbstractIntegrationProvider` (implementing the
`\OCA\OpenRegister\Service\Integration\IntegrationProvider` contract) and
declares stable metadata: id `sync-contract`, a translated label `Synced from`,
icon `SyncOutline`, group `workflow`, required app `integriq`, and storage
strategy `query-time`.

#### Scenario: Provider is discoverable in the registry

- **GIVEN** an instance with a compatible OpenRegister and
  `integriq.storage_migrated = true`
- **WHEN** OR's `IntegrationRegistry` enumerates providers for an object that
  Integriq has synced
- **THEN** the `sync-contract` provider is returned with its declared metadata
- **AND** OR renders a `Synced from` leaf in the object's sidebar.
- @e2e exclude covered by `tests/Unit/Service/Integration/SynchronizationContractProviderContractTest.php::testBootMakesTheProviderDiscoverableInTheRegistry` and `tests/Unit/Service/Integration/SynchronizationContractProviderContractTest.php::testTheLeafDeclaresItsMetadataAndAddsNoPermissionOfItsOwn` (phpunit); boot hands the provider to OpenRegister's registry, which returns it by `sync-contract` with its metadata; the sidebar leaf itself is OpenRegister's rendering

### Requirement: Read-only, RBAC-inherited provider (REQ-OCIP-002)

The provider MUST be read-only: `get`, `create`, `update` and `delete` MUST
throw `NotImplementedException` (inherited from `AbstractIntegrationProvider`),
because synchronization contracts are owned by the sync engine, not by end
users. `requiresPermission()` MUST return null so that leaf visibility rides
entirely on the target object's RBAC and adds no independent authorization
surface.

#### Scenario: Mutation verbs are rejected

- **WHEN** any caller invokes `create`/`update`/`delete`/`get` on the provider
- **THEN** a `NotImplementedException` is thrown and no contract state changes.
- @e2e exclude covered by `tests/Unit/Service/Integration/SynchronizationContractProviderContractTest.php::testEveryMutationVerbIsRefused` (phpunit); get, create, update and delete each throw NotImplementedException and saveObject is never called

#### Scenario: Visibility follows the object

- **GIVEN** a user who cannot read a synced OR object
- **WHEN** the sidebar is rendered for that object
- **THEN** the provider contributes no leaf content the user is not already
  entitled to see (no independent RBAC bypass).
- @e2e exclude covered by `tests/Unit/Service/Integration/SynchronizationContractProviderContractTest.php::testTheLeafDeclaresItsMetadataAndAddsNoPermissionOfItsOwn` and `tests/Unit/Service/Integration/SynchronizationContractProviderContractTest.php::testTheQueryFiltersOnTheTargetIdOnly` (phpunit); requiresPermission() is null, so OpenRegister shows the leaf only with the object the user may read, and the leaf's query asks only for contracts of that object's id; backend behaviour behind OpenRegister's sidebar

### Requirement: Provenance projection via targetId query (REQ-OCIP-003)

On `list(register, schema, objectId, filters)` the provider MUST query OR
storage for `synchronization_contract` objects whose `targetId` equals the
object id, setting register/schema context through `setRegister()`/`setSchema()`
and filtering on `targetId` ONLY — register and schema MUST NOT be passed inside
the `filters` array (doing so leaks slug strings as property filters that match
nothing). It MUST map `_limit`/`_page` onto `limit`/`offset` (a page is `_limit` rows, default 50, so page n starts at (n - 1) x `_limit`) and
project each contract to a generic-card row (`id`, `title` = resolved
synchronization name, `subtitle` = last-sync summary, `url` = deep-link into the
Integriq synchronization detail page) plus raw provenance fields
(`synchronizationId`, `originId`, `originHash`, `targetLast*`,
`sourceLastChecked`). Synchronization display-names MUST be resolved with a
per-call memo and MUST fall back to a short-id label when a synchronization is
unreadable, so the leaf never fails on name resolution.

#### Scenario: Synced object shows its origin

- **GIVEN** an OR object with a `synchronization_contract` whose `targetId`
  matches it
- **WHEN** the provider's `list()` runs for that object
- **THEN** it returns a row titled with the synchronization's name, subtitled
  with the last-sync time, deep-linking to the sync detail page
- **AND** an object with no contract returns an empty list.
- @e2e exclude covered by `tests/Unit/Service/Integration/SynchronizationContractProviderContractTest.php::testGoldenRowsAndQueries` and `tests/Unit/Service/Integration/SynchronizationContractProviderContractTest.php::testTheQueryFiltersOnTheTargetIdOnly` (phpunit); the contract whose targetId is the object gives a row titled with the synchronization's name, subtitled 'Last synced <date>', linking to /apps/integriq/synchronizations/<id>

#### Scenario: A page of its own size

- **GIVEN** an object with more contracts than one page holds
- **WHEN** the sidebar asks for `_limit=10` and `_page=3`
- **THEN** the query asks for 10 rows starting at row 20.
- @e2e exclude covered by `tests/Unit/Service/Integration/SynchronizationContractProviderContractTest.php::testAPageOfItsOwnSizeStartsAfterThePreviousPage` (phpunit); backend behaviour with no browser surface

### Requirement: Availability gated on storage migration (REQ-OCIP-004)

`isEnabled()` and `health()` MUST read the `integriq.storage_migrated`
app-config flag and treat the provider as available only when it equals
`'true'`. Before cutover, `list()` MUST return `[]` and `health()` MUST report
`status: unavailable` with an operator-facing message, so the leaf appears only
once synchronization contracts actually live in OR storage.

#### Scenario: Hidden before cutover

- **GIVEN** `integriq.storage_migrated = false`
- **WHEN** the sidebar renders and `health()` is polled
- **THEN** `list()` returns `[]` and `health()` reports `unavailable`.
- @e2e exclude covered by `tests/Unit/Service/Integration/SynchronizationContractProviderContractTest.php::testBeforeTheStorageMigrationTheLeafStaysEmpty` (phpunit); storage_migrated false: list() is [] without a query and health() is unavailable

### Requirement: Soft-fail registration when OpenRegister is absent (REQ-OCIP-005)

`Application::boot()` MUST guard the `IntegrationRegistry` registration with
`class_exists()` and a try/catch so that Integriq boots cleanly on an
instance whose OpenRegister predates the pluggable registry or is not installed
— resulting in no leaf and no fatal error.

#### Scenario: Boot on an incompatible OpenRegister

- **GIVEN** an instance without OR's `IntegrationRegistry` class
- **WHEN** Integriq boots
- **THEN** the registration is a no-op, no exception propagates, and the app
  functions normally without the provenance leaf.
- @e2e exclude covered by `tests/Unit/Service/Integration/SynchronizationContractProviderContractTest.php::testBootCarriesOnWhenTheRegistryCannotBeResolved` (phpunit); when the registry cannot be resolved boot logs one warning and no exception propagates
