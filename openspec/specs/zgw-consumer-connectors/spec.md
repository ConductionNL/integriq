# zgw-consumer-connectors Specification

## Purpose

TBD - created by archiving change zgw-connectors-for-dossiq. Update Purpose after archive.

## Requirements

### Requirement: Six packaged, slug-referenced ZGW consumer sets (REQ-ZGWC-001)

Integriq MUST ship configuration sets `zgw-zaken`, `zgw-documenten`,
`zgw-catalogi`, `zgw-besluiten`, `zgw-objecten` and `zgw-notificaties`, each
a source template with `jwt-zgw` auth (the Objecten API's `token` for
`zgw-objecten`) and `apiVersion`, synchronizations and
mappings referenced by slug (ADR-015). Every mapping MUST pass the store's
own ZGW resource through unchanged, so a bound schema holds the store's own
shape; no set MUST translate it to another shape or version (design D5). No set MUST name a fleet app.

#### Scenario: The zaken set pulls a 1.6 store
- GIVEN a mock-mode source with `apiVersion = 1.6` and three fixture zaken
- WHEN the `zgw-zaken` set is installed and its synchronization runs
- THEN three objects carrying the remote urls exist in the bound schema, each with a synchronization contract whose origin id is that url
- @e2e exclude covered by `tests/Unit/Service/Zgw/ZgwSetPullFixtureTest.php::testEachDataSetPullsThreeFixtureResourcesIntoTheBoundSchema` (phpunit); the real installer and synchronization engine pull a recorded Zaken API 1.6 page (the mock-mode transport, design D1) into the bound schema: three objects carrying the remote urls, each contract keyed on that url

#### Scenario: A bound schema holds the store's own shape
- GIVEN a mock-mode source whose zaken carry the store's own ZGW fields
- WHEN the `zgw-zaken` set's synchronization runs
- THEN each object in the bound schema carries every field of its zaak as the store sent it, untranslated, and no set file names a translator
- @e2e exclude covered by `tests/Unit/Service/Zgw/ZgwSetPullFixtureTest.php::testEachDataSetPullsThreeFixtureResourcesIntoTheBoundSchema` and `tests/Unit/Service/Zgw/ZgwSetPullFixtureTest.php::testNoSetFileNamesATranslator` (phpunit); every field of each pulled resource lands untranslated, and no key or value in the set files or the set catalogue names a translator

### Requirement: A set binds to an operator-chosen register and schema (REQ-ZGWC-002)

Installing a set MUST ask for a target `register` and `schema`, bind the
set's pulls to write into it and its write-backs to read from it, and refuse a second set on a
schema already bound, naming the set that holds it.

#### Scenario: An operator binds zaken to the case schema
@e2e tests/e2e/zgw-set-install.spec.ts
- GIVEN the installer and a target schema
- WHEN the operator installs `zgw-zaken` against it
- THEN the synchronization targets that schema and the source page shows the binding
- e2e: `tests/e2e/zgw-set-install.spec.ts`

#### Scenario: A second set on the same schema is refused
@e2e tests/e2e/zgw-set-install.spec.ts
- GIVEN `zgw-zaken` bound to a schema
- WHEN the operator installs `zgw-objecten` against the same schema
- THEN the installer refuses and names `zgw-zaken`
- e2e: `tests/e2e/zgw-set-install.spec.ts`

### Requirement: An external change shows within a minute and a local change writes back (REQ-ZGWC-003)

`zgw-notificaties` MUST register one abonnement per installed component and
an inbound notification MUST trigger a pull of the one resource it names. A
local change on a `zaken`, `documenten`, `besluiten` or `objecten` object
MUST be pushed by the set's write-back synchronization; a remote refusal
MUST keep the local change and set `syncStatus = conflict`.

#### Scenario: A remote status change arrives
- GIVEN an installed `zgw-zaken` set and an abonnement
- WHEN a notification for one zaak arrives at the callback
- THEN only that zaak is pulled and its local object reflects the new status
- @e2e exclude covered by `tests/Unit/Service/Zgw/ZgwNotificationPullListenerTest.php::testAStatusChangePullsOnlyItsZaak` and `tests/Unit/Service/Zgw/ZgwSetPullFixtureTest.php::testEachDataSetPullsThreeFixtureResourcesIntoTheBoundSchema` (phpunit); a status notification reads only its zaak and runs it as one item through the zaken pull, whose url-keyed contract updates the same local object rather than adding one

#### Scenario: The store refuses a write-back
- GIVEN a local edit on a zaak and a remote that answers 400
- WHEN the push runs
- THEN the local edit stays and the object carries `syncStatus = conflict`
- @e2e exclude covered by `tests/Unit/Service/SynchronizationWriteBackTest.php::testARefusalKeepsTheEditAndMarksAConflict` (phpunit); the edited object is saved back with syncStatus conflict added
