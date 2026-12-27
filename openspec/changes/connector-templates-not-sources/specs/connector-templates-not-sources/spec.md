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

## MODIFIED Requirements

### Requirement: Pre-built outbound-messaging source seeds

Integriq SHALL ship five messaging connector templates in
`lib/Settings/connector-templates/messaging/`: `cmcom-sms`, `messagebird-sms`,
`twilio-sms`, `whatsapp-cloud-api` and `whatsapp-bsp`. The register import
SHALL NOT create a source from them. Each template SHALL carry the slug the
OpenRegister outbound-messaging dispatch leaf and pipelinq's SMS and WhatsApp
clients look up, the production REST base URL as `location`, `auth: "apikey"`,
`isEnabled: false`, and a mock fixture (`configuration.mock: true` and a
`configuration.mockResponse` whose message id contains `MOCK`). No template
SHALL carry a credential: Twilio's HTTP Basic pair is named by
`configuration.authentication.credentialRef` and held in the credential broker.
No end-user input SHALL reach the request base URL, so there is no SSRF
surface.

#### Scenario: The messaging templates ship and are not seeded

- GIVEN a fresh install of integriq
- WHEN `InitializeRegister` runs
- THEN no source with slug `cmcom-sms`, `messagebird-sms`, `twilio-sms`,
  `whatsapp-cloud-api` or `whatsapp-bsp` is created
- AND the Store lists the five templates under Messaging
- @e2e exclude covered by `tests/Unit/Settings/MessagingSourceTemplatesTest.php::testTheRegisterDoesNotSeedIt` and `::testTemplateIsListedUnderMessaging` (phpunit); the merged register carries none of the five slugs and the catalogue lists each under Messaging

#### Scenario: A messaging template is sound

- GIVEN one of the five messaging templates
- WHEN it is read from the template library
- THEN its source validates against the `source` schema, ships disabled with
  `auth = "apikey"`, answers from its mock fixture, and carries no credential
- @e2e exclude covered by `tests/Unit/Settings/MessagingSourceTemplatesTest.php` (phpunit) and `npm run check:connector-templates`

#### Scenario: OR messaging dispatch finds an instantiated source

- GIVEN an administrator chose Instantiate on the CM.com SMS card
- WHEN the OpenRegister outbound-messaging dispatch leaf resolves `cmcom-sms`
  for a send
- THEN the resolution succeeds and the send is answered from the mock fixture
  until the administrator turns mock mode off
- AND on an install where nobody instantiated it, the dispatch reports the
  source as missing instead of sending
- @e2e exclude Cross-app backend behaviour, verified against the OR dispatch endpoint, not a browser flow.

### Requirement: Pre-built KvK and OpenCorporates source seeds

Integriq SHALL seed a pre-built `source` object with `@self.slug = "kvk"`
(register `integriq`, schema `source`) on app install and upgrade, delivered
as the ADR-037 fragment `lib/Settings/register.d/kvk-source.json` and
materialised idempotently by `@self.slug`, with the production REST base URL
as `location` and `auth: "apikey"` without a key. The KvK source stays seeded
until its consumers in integriq (the KvK property source and the registry
subscription) can create it from a template.

Integriq SHALL ship OpenCorporates as a connector template,
`lib/Settings/connector-templates/company/opencorporates.json`, with slug
`opencorporates`, the production base URL
`https://api.opencorporates.com/v0.4`, `auth: "apikey"`, `isEnabled: false`
and its mock fixture. The register import SHALL NOT create it.

#### Scenario: kvk materialises and opencorporates does not

- GIVEN OpenRegister is installed and enabled
- WHEN `occ app:enable integriq` (or an upgrade) runs `InitializeRegister`
- THEN one `source` object with `@self.slug = "kvk"` (location
  `https://api.kvk.nl/api/v2`, `auth = "apikey"`, enabled only in mock mode)
  exists in register `integriq`
- AND no source with slug `opencorporates` is created
- @e2e exclude covered by `tests/Unit/Settings/SeededSourcesMaterialiseTest.php::testTheKvkAndOpencorporatesSourcesMaterialiseOnce` (phpunit)

#### Scenario: KvK seed re-import is idempotent

- GIVEN the `kvk` source already exists from a prior install
- WHEN `InitializeRegister` runs again
- THEN no duplicate `kvk` source is created (matched by `@self.slug`)
- @e2e exclude covered by `tests/Unit/Settings/SeededSourcesMaterialiseTest.php::testNoSeededSourceSlugIsDeclaredTwice` (phpunit)

#### Scenario: The OpenCorporates template is sound

- GIVEN the OpenCorporates template
- WHEN it is read from the template library
- THEN its source validates against the `source` schema, ships disabled,
  answers from its mock fixture, and the Store lists it under Company data
- @e2e exclude covered by `tests/Unit/Settings/BookkeepingAndCompanySourceTemplatesTest.php` (phpunit) and `npm run check:connector-templates`

#### Scenario: OR company lookup finds an instantiated OpenCorporates source

- GIVEN an administrator chose Instantiate on the OpenCorporates card
- WHEN OpenRegister's `OpenCorporatesProvider` resolves `opencorporates`
- THEN the resolution succeeds and the lookup is answered from the mock fixture
  until the administrator turns mock mode off
- AND on an install where nobody instantiated it, the lookup reports the source
  as missing
- @e2e exclude Cross-app backend behaviour, verified against the OR lookup endpoint, not a browser flow.
