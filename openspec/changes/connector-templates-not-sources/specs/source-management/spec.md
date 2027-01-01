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
SHALL carry a credential: each names it by
`configuration.authentication.credentialRef` (Twilio's HTTP Basic pair, the
CM.com and WhatsApp BSP product tokens, the MessageBird access key and the
WhatsApp Cloud API token), held in the credential broker, and no template asks
for a secret in a header or query parameter.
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
- @e2e exclude covered by `tests/Unit/Settings/SourceTemplateSetsTest.php` (phpunit) and `npm run check:connector-templates`

#### Scenario: OR company lookup finds an instantiated OpenCorporates source

- GIVEN an administrator chose Instantiate on the OpenCorporates card
- WHEN OpenRegister's `OpenCorporatesProvider` resolves `opencorporates`
- THEN the resolution succeeds and the lookup is answered from the mock fixture
  until the administrator turns mock mode off
- AND on an install where nobody instantiated it, the lookup reports the source
  as missing
- @e2e exclude Cross-app backend behaviour, verified against the OR lookup endpoint, not a browser flow.
