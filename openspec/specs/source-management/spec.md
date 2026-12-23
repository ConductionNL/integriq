---
status: implemented
retrofit: true
---

# Source Management

## Purpose

Integriq provides a Sources section in its SPA where administrators can
browse, create, edit, and test external source connections (APIs, databases,
registers). A Source is the foundational entity that describes how to connect to
an external system — its URL, authentication type, headers, and rate-limit
configuration. This spec covers the **observable browser UI behaviour** of the
Sources section plus the backend call/rate-limit internals (covered by PHPUnit
and Newman). It is a retrofit spec: the code already exists.
## Requirements

### Requirement: Source Management UI (REQ-SRC-UI-001)

Integriq MUST provide a Sources section in its SPA where administrators can
browse, create, edit, delete, and test source connections.

#### Scenario: sources list page mounts and shows content

- GIVEN an authenticated admin visits the integriq app
- WHEN they navigate to the Sources section via the sidebar nav or direct URL `/apps/integriq/sources`
- THEN the Sources index page renders inside the main content area with content visible

#### Scenario: add source button opens the creation modal

- GIVEN the Sources index page is loaded
- WHEN the user clicks the "Add Item" button
- THEN a modal or dialog opens containing the source creation form fields

#### Scenario: source logs sub-page mounts

- GIVEN an authenticated admin
- WHEN they navigate to the Source logs page at `/apps/integriq/sources/logs`
- THEN the page mounts and renders the main content area

### Requirement: External HTTP source call (REQ-SRC-001)

The system SHALL dispatch HTTP calls to external sources via `CallService`,
applying source-configured authentication (bearer, basic, API key, JWT),
headers, rate-limit tracking, and response normalisation. All call records are
persisted as `call_log` objects in OpenRegister.


#### Scenario: bearer auth header is applied

- **GIVEN** a source with bearer auth configured
- **WHEN** a call is dispatched
- **THEN** the `Authorization: Bearer <token>` header is included.
- @e2e exclude covered by `tests/Unit/Service/CallServiceTest.php::testGuzzlePathCallLogRedactsAuthorizationHeaderWithoutAffectingRealRequest` (phpunit); backend behaviour with no browser surface

#### Scenario: rate-limit zero blocks the call

- **GIVEN** a source whose rate-limit remaining reaches zero
- **WHEN** a call is attempted
- **THEN** a 429 exception is raised and the call is not dispatched.
- @e2e exclude covered by `tests/Unit/Service/CallServiceTailBranchesTest.php::testExhaustedRateLimitIsRefused` (phpunit); backend behaviour with no browser surface

#### Scenario: dispatched call is logged

- **GIVEN** a dispatched call
- **WHEN** the response is received
- **THEN** a `call_log` record is persisted with the source id, status code, and duration.
- @e2e exclude covered by `tests/Unit/Service/CallServiceTest.php::testADispatchedCallIsLoggedWithSourceStatusAndDuration` (phpunit); backend behaviour with no browser surface

### Requirement: Source connection test (REQ-SRC-002)

The system SHALL provide a `POST /api/sources/{id}/test` endpoint that
dispatches a single test call to the source and returns the response body and
status code without persisting a log record.


#### Scenario: reachable source returns status and body

- **GIVEN** a source with a reachable URL
- **WHEN** the test endpoint is called
- **THEN** the response contains the upstream status code and body.
- @e2e exclude covered by `tests/Unit/Controller/SourcesControllerConnectionTestTest.php::testAReachableSourceAnswersTheUpstreamStatusAndBody` (phpunit); backend behaviour with no browser surface

#### Scenario: unreachable source returns a descriptive error

- **GIVEN** a source with an unreachable URL
- **WHEN** the test endpoint is called
- **THEN** a descriptive error response is returned rather than a 500 crash.
- @e2e exclude covered by `tests/Unit/Controller/SourcesControllerConnectionTestTest.php::testFailedOutcomesAnswer502` (phpunit); backend behaviour with no browser surface

### Requirement: External integration sources SHALL support mock-mode fixtures

A seeded source consumed by an OpenRegister external integration leaf SHALL support an opt-in mock mode so the leaf is demonstrably functional end-to-end without real upstream credentials.

A mock-mode source fragment SHALL set `configuration.mock: true` and
`configuration.mockResponse` to a body shaped exactly like the real upstream
response, and MAY set `configuration.isEnabled: true` (safe — mock means no
upstream call and no secret is read). The OpenRegister `ExternalIntegrationRouter`
short-circuits a `configuration.mock===true` source and returns the
`mockResponse` body without a real HTTP call. The production `location` SHALL
remain the real upstream endpoint, and the fragment's `$comment` SHALL document
the go-live steps (set the real credential, remove `configuration.mock`).

The 8 external integration sources — `kvk`, `opencorporates`, `brp-haalcentraal`,
`cmcom-sms`, `messagebird-sms`, `twilio-sms`, `whatsapp-cloud-api`,
`whatsapp-bsp` — SHALL ship mock-mode fixtures so a fresh install demonstrates
company lookup, person lookup, and SMS/WhatsApp dispatch out of the box.

#### Scenario: KvK source returns canned companies in mock mode

- **WHEN** the `kvk` source is flagged `configuration.mock:true` with a
  `{ resultaten: [...] }` `mockResponse`
- **THEN** the OpenRegister KvK leaf returns the canned Dutch companies without a
  real KvK API call
- @e2e exclude covered by `tests/Unit/Settings/SourceMockModeSeedTest.php::testKvkShipsCannedCompaniesInMockMode` (phpunit); the shipped kvk seed is mock flagged and carries a resultaten list of numbered companies

#### Scenario: BRP source returns a fake test person plus audit meta

- **WHEN** the `brp-haalcentraal` source is flagged mock with a `{ personen: [...] }`
  `mockResponse` (fake BSN `999990019`) and a `mockMeta`
- **THEN** the BRP leaf returns the canned person plus a synthesized Wet-BRP
  audit `meta` (`status`, `durationMs`, `correlationId`) without a real
  HaalCentraal call, and no real person's BSN is used
- @e2e exclude covered by `tests/Unit/Settings/SourceMockModeSeedTest.php::testBrpShipsAFakeTestPersonAndAuditMeta` (phpunit); the shipped brp-haalcentraal seed is mock flagged, leads with the fake BSN 999990019 and carries a mockMeta with status, durationMs and correlationId

#### Scenario: SMS/WhatsApp sources return a canned send-success in mock mode

- **WHEN** a `cmcom-sms` / `messagebird-sms` / `twilio-sms` /
  `whatsapp-cloud-api` / `whatsapp-bsp` source is flagged mock with a
  vendor-shaped success `mockResponse`
- **THEN** the message-dispatch leaf returns `{ status: 'sent', source, response }`
  carrying the mock message id (`MOCK-SMS-…` / `wamid.MOCK…`) without sending a
  real message
- @e2e exclude covered by `tests/Unit/Settings/SourceMockModeSeedTest.php::testMessagingSourcesShipACannedSendSuccessInMockMode` (phpunit); the five shipped messaging seeds are mock flagged and each canned body carries a MOCK message id

#### Scenario: removing the mock flag restores the real upstream call

- **WHEN** an operator sets the real credential on a mock-flagged source and
  removes `configuration.mock`
- **THEN** the leaf performs the real upstream call against the production
  `location` with no other change required
- @e2e exclude covered by `tests/Unit/Service/SynchronizationMockSourceFetchTest.php::testRemovingTheMockFlagRestoresTheRealCall` and `tests/Unit/Service/SynchronizationMockSourceFetchTest.php::testALiveSourceStillCallsOut` (phpunit); with `configuration.mock` removed or off, the fetch calls the source through CallService and reads the upstream answer, even when the old `mockResponse` is still there

### Requirement: Pre-built BRP HaalCentraal source seed

Integriq SHALL seed a pre-built `source` object with
`@self.slug = "brp-haalcentraal"` (register `openconnector`, schema `source`)
on app install/upgrade, so the OpenRegister BRP person-lookup integration leaf
— which routes through `OCA\Integriq\Db\SourceMapper::find('brp-haalcentraal')`
— resolves a base URL out of the box. The seed SHALL ship dormant
(`isEnabled: false`) with the production HaalCentraal Personen v2.0 base URL
(`https://api.haalcentraal.nl/brp/v2.0`) as `location` and `auth: "oauth"`, and
SHALL carry the OAuth2 client_credentials + mutual-TLS configuration shape that
`CallService` consumes — an `Authorization: Bearer {{ oauthToken(source) }}`
header, a `configuration.authentication` block
(`grant_type: client_credentials`, `authentication: body`, the RvIG `tokenUrl`)
with **empty** `scope` / `client_id` / `client_secret`, and **empty**
`configuration.cert` / `configuration.ssl_key` PEM placeholders — so a fresh
install never carries a secret or certificate and the OR provider degrades
gracefully until an operator configures the OAuth credentials + PKIoverheid
client certificate and enables the source.

The seed SHALL be delivered as an ADR-037 register fragment
(`lib/Settings/register.d/brp-haalcentraal-source.json`, a `components.objects`
array) so it is merged into the register descriptor by `InitializeRegister` and
materialised idempotently by `@self.slug` via OpenRegister's `ImportHandler`.

#### Scenario: brp-haalcentraal source materialises on install

- GIVEN OpenRegister is installed and enabled
- WHEN `occ app:enable integriq` (or an upgrade) runs `InitializeRegister`
- THEN a `source` object with `@self.slug = "brp-haalcentraal"` (location
  `https://api.haalcentraal.nl/brp/v2.0`) exists in register `integriq`,
  schema `source`, with `auth = "oauth"`, and it is enabled only in mock mode
  (`configuration.mock = true` with a `mockResponse`), never against the live API
- @e2e exclude covered by `tests/Unit/Settings/SeededSourcesMaterialiseTest.php::testTheBrpHaalCentraalSourceMaterialisesOnce` (phpunit); the descriptor InitializeRegister imports (integriq_register.json plus every register.d fragment, merged in its order) holds one brp-haalcentraal source in register integriq at the HaalCentraal v2.0 URL with oauth, enabled only with its mock fixture

#### Scenario: seed ships OAuth2 + mTLS config without secrets

- GIVEN the seeded `brp-haalcentraal` source
- WHEN an operator inspects its `configuration`
- THEN the `Authorization` header is `Bearer {{ oauthToken(source) }}`, the
  `configuration.authentication.grant_type` is `client_credentials` with an
  empty `client_id` / `client_secret` / `scope`, and `configuration.cert` /
  `configuration.ssl_key` are empty placeholders
- @e2e exclude covered by `tests/Unit/Settings/BrpHaalCentraalSourceSeedTest.php::testTheSeedShipsOauth2AndMtlsConfigWithoutSecrets` (phpunit); the shipped brp-haalcentraal seed renders Bearer {{ oauthToken(source) }}, grants client_credentials with empty client_id, client_secret and scope, and leaves cert and ssl_key empty

#### Scenario: BRP seed re-import is idempotent

- GIVEN the `brp-haalcentraal` source already exists from a prior install
- WHEN `InitializeRegister` runs again
- THEN no duplicate `brp-haalcentraal` source is created (matched by `@self.slug`)
- @e2e exclude covered by `tests/Unit/Settings/SeededSourcesMaterialiseTest.php::testTheBrpHaalCentraalSourceMaterialisesOnce` and `tests/Unit/Settings/SeededSourcesMaterialiseTest.php::testNoSeededSourceSlugIsDeclaredTwice` (phpunit); the imported descriptor carries brp-haalcentraal exactly once by @self.slug, the key OpenRegister's import matches on, so a second run updates it instead of adding one

#### Scenario: OR BRP lookup no longer reports source-missing

- GIVEN the seeded dormant `brp-haalcentraal` source exists
- WHEN OpenRegister's `BrpPersoonProvider` resolves the source for a person lookup
- THEN the resolution succeeds (the source is found) and the lookup degrades to
  `{ unavailable: true, cause: 'upstream-service-down' }` rather than a
  `openconnector-source-missing` failure
- @e2e exclude Cross-app backend behaviour — verified against the OR lookup endpoint, not a browser flow.

### Requirement: Pre-built KvK and OpenCorporates source seeds

Integriq SHALL seed a pre-built `source` object with `@self.slug = "kvk"`
and a pre-built `source` object with `@self.slug = "opencorporates"` (register
`openconnector`, schema `source`) on app install/upgrade, so the OpenRegister
company-lookup integration leaves — which route through
`OCA\Integriq\Db\SourceMapper::find('kvk')` /
`::find('opencorporates')` — resolve a base URL out of the box. Each seed SHALL
ship dormant (`isEnabled: false`) with the production REST base URL as
`location` and `auth: "apikey"` **without** a key, so a fresh install never
carries a secret and the OR providers degrade gracefully until an operator
configures the API key and enables the source.

Both seeds SHALL be delivered as ADR-037 register fragments
(`lib/Settings/register.d/kvk-source.json` and
`lib/Settings/register.d/opencorporates-source.json`, each a
`components.objects` array) so they are merged into the register descriptor by
`InitializeRegister` and materialised idempotently by `@self.slug` via
OpenRegister's `ImportHandler`.

#### Scenario: kvk and opencorporates sources materialise on install

- GIVEN OpenRegister is installed and enabled
- WHEN `occ app:enable integriq` (or an upgrade) runs `InitializeRegister`
- THEN a `source` object with `@self.slug = "kvk"` (location
  `https://api.kvk.nl/api/v2`) and a `source` object with
  `@self.slug = "opencorporates"` (location
  `https://api.opencorporates.com/v0.4`) exist in register `integriq`,
  schema `source`, each with `auth = "apikey"`, enabled only in mock mode
- @e2e exclude covered by `tests/Unit/Settings/SeededSourcesMaterialiseTest.php::testTheKvkAndOpencorporatesSourcesMaterialiseOnce` (phpunit); one kvk and one opencorporates source in register integriq at their production URLs with apikey, enabled only with their mock fixtures

#### Scenario: KvK and OpenCorporates seed re-import is idempotent

- GIVEN the `kvk` and `opencorporates` sources already exist from a prior install
- WHEN `InitializeRegister` runs again
- THEN no duplicate `kvk` or `opencorporates` source is created (matched by `@self.slug`)
- @e2e exclude covered by `tests/Unit/Settings/SeededSourcesMaterialiseTest.php::testTheKvkAndOpencorporatesSourcesMaterialiseOnce` and `tests/Unit/Settings/SeededSourcesMaterialiseTest.php::testNoSeededSourceSlugIsDeclaredTwice` (phpunit); each is carried once by @self.slug in the imported descriptor

#### Scenario: OR company lookup no longer reports source-missing

- GIVEN the seeded dormant `kvk` and `opencorporates` sources exist
- WHEN OpenRegister's `KvkProvider` / `OpenCorporatesProvider` resolves the
  source for a company lookup
- THEN the resolution succeeds (the source is found) and the lookup degrades to
  `{ unavailable: true, cause: 'upstream-service-down' }` rather than a
  `openconnector-source-missing` failure
- @e2e exclude Cross-app backend behaviour — verified against the OR lookup endpoint, not a browser flow.

### Requirement: Pre-built outbound-messaging source seeds

Integriq SHALL seed five pre-built `source` objects (register
`openconnector`, schema `source`) on app install/upgrade — `cmcom-sms`,
`messagebird-sms`, `twilio-sms`, `whatsapp-cloud-api`, and `whatsapp-bsp` — so
the OpenRegister outbound-messaging dispatch leaf (which routes through
`OCA\Integriq\Db\SourceMapper::find(<slug>)` →
`ExternalIntegrationRouter` → `CallService::call`) and pipelinq's per-provider
SMS/WhatsApp transport clients resolve a base URL out of the box. Each seed
SHALL ship dormant (`isEnabled: false`) with the production REST base URL as
`location` and the vendor's auth shape (`auth: "apikey"` with an empty
credential placeholder), so a fresh install never carries a secret and the
dispatch leaf degrades gracefully until an operator configures the credential
and enables the source.

All five seeds SHALL be delivered as ADR-037 register fragments
(`lib/Settings/register.d/cmcom-sms-source.json`,
`messagebird-sms-source.json`, `twilio-sms-source.json`,
`whatsapp-cloud-api-source.json`, `whatsapp-bsp-source.json`, each a
`components.objects` array) so they are merged into the register descriptor by
`InitializeRegister` and materialised idempotently by `@self.slug` via
OpenRegister's `ImportHandler`. No end-user input SHALL reach the request base
URL — the base URL is admin-owned on the source and only the message
body/recipient travels in the POST body — so there is no SSRF surface.

#### Scenario: messaging sources materialise on install

- GIVEN OpenRegister is installed and enabled
- WHEN `occ app:enable integriq` (or an upgrade) runs `InitializeRegister`
- THEN `source` objects with `@self.slug` of `cmcom-sms`, `messagebird-sms`,
  `twilio-sms`, `whatsapp-cloud-api`, and `whatsapp-bsp` exist in register
  `integriq`, schema `source`, each with `auth = "apikey"`, enabled only in
  mock mode
- @e2e exclude covered by `tests/Unit/Settings/SeededSourcesMaterialiseTest.php::testTheMessagingSourcesMaterialiseOnce` (phpunit); the five messaging sources each once in register integriq with apikey, enabled only with their mock fixtures

#### Scenario: Messaging seed re-import is idempotent

- GIVEN the five messaging sources already exist from a prior install
- WHEN `InitializeRegister` runs again
- THEN no duplicate messaging source is created (matched by `@self.slug`)
- @e2e exclude covered by `tests/Unit/Settings/SeededSourcesMaterialiseTest.php::testTheMessagingSourcesMaterialiseOnce` and `tests/Unit/Settings/SeededSourcesMaterialiseTest.php::testNoSeededSourceSlugIsDeclaredTwice` (phpunit); each messaging source is carried once by @self.slug in the imported descriptor

#### Scenario: OR messaging dispatch no longer reports source-missing

- GIVEN the seeded dormant messaging sources exist
- WHEN the OpenRegister outbound-messaging dispatch leaf resolves one of the
  five sources for a send
- THEN the resolution succeeds (the source is found) and the dispatch degrades
  to `{ unavailable: true, cause: 'upstream-service-down' }` rather than a
  `openconnector-source-missing` failure
- @e2e exclude Cross-app backend behaviour — verified against the OR dispatch endpoint, not a browser flow.

### Requirement: Pre-built xWiki source seed

Integriq SHALL seed a pre-built `source` object with `@self.slug = "xwiki"`
(register `openconnector`, schema `source`) on app install/upgrade, so the
OpenRegister xWiki integration leaf — which routes through
`OCA\Integriq\Db\SourceMapper::find('xwiki')` — resolves a base URL out of
the box. The seed SHALL ship dormant (`isEnabled: false`) with a placeholder
`location` and `auth: none`, so a fresh install never points at an unintended
host and the OR provider degrades gracefully until an operator configures it.

The seed SHALL be delivered as an ADR-037 register fragment
(`lib/Settings/register.d/xwiki-source.json`, a `components.objects` array) so it
is merged into the register descriptor by `InitializeRegister` and materialised
idempotently by `@self.slug` via OpenRegister's `ImportHandler`.

#### Scenario: xwiki source materialises on install

- GIVEN OpenRegister is installed and enabled
- WHEN `occ app:enable integriq` (or an upgrade) runs `InitializeRegister`
- THEN a `source` object with `@self.slug = "xwiki"` exists in register
  `integriq`, schema `source`, with `auth = "none"`, `isEnabled = false`,
  and a non-empty `location`
- @e2e exclude covered by `tests/Unit/Settings/SeededSourcesMaterialiseTest.php::testTheXwikiSourceMaterialisesOnceAndDormant` (phpunit); one xwiki source in register integriq, auth none, isEnabled false, a non-empty location

#### Scenario: xWiki seed re-import is idempotent

- GIVEN the `xwiki` source already exists from a prior install
- WHEN `InitializeRegister` runs again
- THEN no duplicate `xwiki` source is created (matched by `@self.slug`)
- @e2e exclude covered by `tests/Unit/Settings/SeededSourcesMaterialiseTest.php::testTheXwikiSourceMaterialisesOnceAndDormant` and `tests/Unit/Settings/SeededSourcesMaterialiseTest.php::testNoSeededSourceSlugIsDeclaredTwice` (phpunit); xwiki is carried once by @self.slug in the imported descriptor

#### Scenario: OR xWiki search no longer reports source-missing

- GIVEN the seeded dormant `xwiki` source exists
- WHEN OpenRegister's `XwikiLinkService` resolves the source for a page search
- THEN the resolution succeeds (the source is found) and the search degrades to
  an empty result with a log line rather than a `openconnector-source-missing`
  failure
- @e2e exclude Cross-app backend behaviour — verified against the OR search endpoint, not a browser flow.


### Requirement: A mock-mode source SHALL answer a synchronization's fetch from its configuration

When a synchronization fetches from a source whose `configuration.mock` is true
(a boolean or its string form), integriq MUST answer the fetch with the source's
`configuration.mockResponse` as a single page with HTTP status 200, and MUST NOT
send a request to the source's `location`. `mockResponse` MAY be an object, a list
or a JSON string; it is read as the body of that one page, so the
synchronization's results position, mapping, contracts and disappearance policy
apply to it exactly as to a live answer. No further page is requested. The answer
MUST NOT be recorded as a call in the call log, because no call was made. An
empty canned list MUST be read as an empty page, not as a failed fetch. A source
whose `configuration.mock` is absent or false MUST be fetched as before.

#### Scenario: a synchronization over a mock source reads the canned records

- **GIVEN** a source with `configuration.mock: true` and a `mockResponse` of
  `{ "results": [ { "id": "a" }, { "id": "b" } ] }`
- **AND** a synchronization over it with `resultsPosition: results`
- **WHEN** the synchronization runs
- **THEN** it reads the two records from one page
- **AND** no request is sent to the source's location
- @e2e exclude covered by `tests/Unit/Service/SynchronizationMockSourceFetchTest.php::testAMockSourceAnswersFromItsConfigurationWithoutACall` (phpunit); the canned records come back as one complete page and the call service is never reached

#### Scenario: a mock source that stopped carrying a record

- **GIVEN** a synchronization over a mock source has written a record
- **WHEN** the source's `mockResponse` loses that record and the synchronization runs again
- **THEN** the fetch is complete and empty, not failed
- **AND** the synchronization's disappearance policy applies to the record
- @e2e source-owned-records::an-employee-who-left-the-directory-is-ended-not-erased
- @e2e exclude covered by `tests/Unit/Service/SynchronizationMockSourceFetchTest.php::testAnEmptyCannedAnswerIsAnEmptyPageNotAFailure` and `tests/Unit/Service/SynchronizationContractFirstTest.php::testAMockSourceThatStopsCarryingARecordAppliesTheDisappearancePolicy` (phpunit); a mock source answers from its canned body without a call, an answer that lost a record is a complete fetch with no failure reason, and the run's disappearance pass retires the record it no longer carries

#### Scenario: a live source is still called

- **GIVEN** a source whose `configuration.mock` is absent or false
- **WHEN** a synchronization over it runs
- **THEN** the source's location is called as before
- @e2e exclude covered by `tests/Unit/Service/SynchronizationMockSourceFetchTest.php::testALiveSourceStillCallsOut` (phpunit); a source with the flag off still reaches the call service
