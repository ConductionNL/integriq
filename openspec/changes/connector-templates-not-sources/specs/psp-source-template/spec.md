## MODIFIED Requirements

### Requirement: A seeded, mock-mode iDEAL payment-source template is discoverable in the Catalog (REQ-001)
The system MUST ship a connector template at `lib/Settings/connector-templates/payments/ideal-ouderbijdrage.json` whose source has `type: payment`, `configuration.provider: log` and `configuration.method: ideal`, which the connector template library MUST surface as a `source-template` Catalog entry with slug `template:ideal-ouderbijdrage` in the category `Payments / open banking`. The register import MUST NOT create a source from it; the demo data keeps its own `ideal-ouderbijdrage` source.

#### Scenario: The template appears in the Catalog's assembled entries
- GIVEN `lib/Settings/connector-templates/payments/ideal-ouderbijdrage.json`
- WHEN `CatalogRegistryService::collect()` is called
- THEN its returned entries include one with slug `template:ideal-ouderbijdrage`
- AND that entry's `category` is `Payments / open banking`
- @e2e exclude covered by `tests/Unit/Service/CatalogRegistryServiceTest.php::testCollectAssemblesFromAllThreeSources` (phpunit); collect() holds template:ideal-ouderbijdrage, categorised 'Payments / open banking'

#### Scenario: The register no longer seeds it
- GIVEN a fresh install of integriq
- WHEN `InitializeRegister` runs
- THEN no register fragment carries an `ideal-ouderbijdrage` source
- @e2e exclude covered by `tests/Unit/Settings/IdealOuderbijdrageSourceTemplateTest.php::testTheRegisterNoLongerSeedsIt` (phpunit)

### Requirement: The seeded configuration produces a working mock iDEAL payment (REQ-002)
The system MUST ship a template configuration that, when passed to the existing `LogPaymentProvider::createPayment()` unchanged, produces a deterministic mock payment envelope whose `extras.method` is `ideal`.

#### Scenario: The template configuration works against the existing mock provider
- GIVEN the `configuration` object from the `ideal-ouderbijdrage` template
- WHEN `LogPaymentProvider::createPayment(sourceConfiguration: $configuration, payload: ['amount' => ['value' => '25.00', 'currency' => 'EUR'], 'description' => 'Schoolreisje groep 6'])` is called
- THEN the returned envelope's `extras['method']` is `ideal`
- AND `paymentStatus` is `open`
- AND no exception is thrown and no network call is attempted
- @e2e exclude covered by `tests/Unit/Settings/IdealOuderbijdrageSourceTemplateTest.php::testSeededConfigurationProducesAWorkingIdealMockPayment` (phpunit); the template configuration through LogPaymentProvider::createPayment gives extras.method ideal and paymentStatus open, with a mock id and sandbox checkout url and no HTTP client involved
