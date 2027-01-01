## ADDED Requirements

### Requirement: A fresh install seeds no sources (REQ-CTS-001)

The register import MUST NOT create `source` objects from `lib/Settings/register.d/`. Every connector definition integriq ships MUST be a template in `lib/Settings/connector-templates/`, from which an administrator creates a source on purpose.

#### Scenario: Installed without demo data
@e2e exclude Playwright test pending as task 5 of this change (fresh install and Instantiate); the build is in, the browser test is not yet
- **GIVEN** a Nextcloud without integriq
- **WHEN** an administrator installs integriq and chooses no demo data
- **THEN** Koppelingen > Bronnen lists no sources
- **AND** the Store lists the DeepL template as a card

#### Scenario: A source from a template
@e2e exclude Playwright test pending as task 5 of this change (fresh install and Instantiate); the build is in, the browser test is not yet
- **GIVEN** that fresh install
- **WHEN** the administrator chooses Instantiate on the DeepL card
- **THEN** one DeepL source exists, disabled, without a credential

### Requirement: Demo sources come only with demo data (REQ-CTS-002)

The demo sources MUST be created only by the demo-data step, and only when the administrator chose demo data.

#### Scenario: Installed with demo data
@e2e exclude covered by `tests/Unit/Service/DemoDataServiceTest.php::testTheDemoSourcesAreImportedIntoIntegriqsOwnRegister` (phpunit); the demo sources reach integriq's register only through the demo step
- **GIVEN** a Nextcloud without integriq
- **WHEN** an administrator installs integriq and chooses demo data
- **THEN** Bronnen lists the demo sources and no other seeded source

### Requirement: Untouched seeded sources are cleaned up (REQ-CTS-003)

A repair step MUST remove a source seeded by an earlier register import only when it was never enabled, never called, not edited since seeding, and not referenced by any synchronization, flow, endpoint or mapping. It MUST keep every other source, including a seed that shipped enabled. The step MUST run only once: after its first complete run it MUST NOT remove anything on a later upgrade or repair, because from then on a disabled, untouched source with a template slug is one an administrator created from that template. A run that could not read every source, call log, synchronization, flow, endpoint and mapping MUST remove nothing and MAY run again on the next upgrade. An occ command MUST list what the step would remove without removing anything, and listing MUST be its default. It MAY remove on an explicit option, but MUST refuse to once the step has run, unless the administrator forces it. The step MUST log each source it removes.

#### Scenario: An untouched seeded source is removed
@e2e exclude covered by `tests/Unit/Service/Source/SeededSourceCleanupTest.php::testUntouchedSeededSourcesAreRemoved` and `::testTheRepairStepRemovesAndReports` (phpunit); a repair step with no page to drive
- **GIVEN** an instance upgraded from a version that seeded the Udemy source, which nobody enabled, called or edited
- **WHEN** the repair step runs
- **THEN** the Udemy source is gone and the log names it

#### Scenario: A used seeded source stays
@e2e exclude covered by `tests/Unit/Service/Source/SeededSourceCleanupTest.php::testAReferencedSourceIsKept` (phpunit); a repair step with no page to drive
- **GIVEN** a seeded Xential source that a synchronization references
- **WHEN** the repair step runs
- **THEN** the Xential source stays as it was

#### Scenario: The dry run removes nothing
@e2e exclude covered by `tests/Unit/Service/Source/SeededSourceCleanupTest.php::testADryRunRemovesNothing` and `::testTheCommandDryRunListsAndRemovesNothing` (phpunit); an occ command, not a browser flow
- **GIVEN** an instance with untouched seeded sources
- **WHEN** an administrator runs the clean-up command with its dry-run option
- **THEN** it lists those sources and every one of them still exists afterwards

#### Scenario: A source created from a template after the clean-up stays
@e2e exclude covered by `tests/Unit/Service/Source/SeededSourceCleanupTest.php::testASourceInstantiatedAfterTheCleanUpSurvivesTheNextRepair` (phpunit); a repair step with no page to drive
- **GIVEN** an instance where the clean-up step has already run once
- **AND** an administrator then creates a DeepL source from its template and leaves it disabled and unedited
- **WHEN** an upgrade or `occ maintenance:repair` runs the step again
- **THEN** the DeepL source stays as it was

#### Scenario: The command does not remove after the clean-up ran
@e2e exclude covered by `tests/Unit/Service/Source/SeededSourceCleanupTest.php::testTheCommandRefusesToRemoveAfterTheCleanUpRan` and `::testTheCommandListsByDefault` (phpunit); an occ command, not a browser flow
- **GIVEN** an instance where the clean-up step has already run once, and an untouched DeepL source created from its template
- **WHEN** an administrator runs the clean-up command, with or without its apply option
- **THEN** the DeepL source stays, and the command says removal needs the force option
