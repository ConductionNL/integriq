## ADDED Requirements

### Requirement: A fresh install seeds no sources (REQ-CTS-001)

The register import MUST NOT create `source` objects from `lib/Settings/register.d/`. Every connector definition integriq ships MUST be a template in `lib/Settings/connector-templates/`, from which an administrator creates a source on purpose.

#### Scenario: Installed without demo data
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** a Nextcloud without integriq
- **WHEN** an administrator installs integriq and chooses no demo data
- **THEN** Koppelingen > Bronnen lists no sources
- **AND** the Store lists the DeepL template as a card

#### Scenario: A source from a template
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** that fresh install
- **WHEN** the administrator chooses Instantiate on the DeepL card
- **THEN** one DeepL source exists, disabled, without a credential

### Requirement: Demo sources come only with demo data (REQ-CTS-002)

The demo sources MUST be created only by the demo-data step, and only when the administrator chose demo data.

#### Scenario: Installed with demo data
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** a Nextcloud without integriq
- **WHEN** an administrator installs integriq and chooses demo data
- **THEN** Bronnen lists the demo sources and no other seeded source

### Requirement: Untouched seeded sources are cleaned up (REQ-CTS-003)

A repair step MUST remove a source seeded by an earlier register import only when it was never enabled, never called, not edited since seeding, and not referenced by any synchronization, flow, endpoint or mapping. It MUST keep every other source. An occ command MUST list what the step would remove without removing anything, and the step MUST log each source it removes.

#### Scenario: An untouched seeded source is removed
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** an instance upgraded from a version that seeded the Udemy source, which nobody enabled, called or edited
- **WHEN** the repair step runs
- **THEN** the Udemy source is gone and the log names it

#### Scenario: A used seeded source stays
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** a seeded Xential source that a synchronization references
- **WHEN** the repair step runs
- **THEN** the Xential source stays as it was

#### Scenario: The dry run removes nothing
@e2e exclude spec first: no build yet, the build change adds the test and drops this line
- **GIVEN** an instance with untouched seeded sources
- **WHEN** an administrator runs the clean-up command with its dry-run option
- **THEN** it lists those sources and every one of them still exists afterwards
