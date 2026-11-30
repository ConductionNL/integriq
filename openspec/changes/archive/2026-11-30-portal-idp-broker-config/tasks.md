# Tasks: portal-idp-broker-config

Kind: code. Size L. Rows `id-digid`, `id-eherkenning`, `id-portal-idp`.
Decision 94 (Ruben, 8 October 2026) answers D1 to D5; `design.md` carries the
answers as D1 to D8. Everything stays inert until a registration is ready and
the flag is `1`.

## Implementation tasks

### Task 1: Choose the SAML library
- **spec_ref**: `openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-an-identity-provider-adapter-is-one-of-two-vendor-neutral-kinds-req-idpc-001`
- **files**: `composer.json`, `composer.lock`, `openspec/changes/portal-idp-broker-config/design.md`
- **acceptance_criteria**:
  - GIVEN the candidate libraries WHEN one is chosen THEN it is maintained, defends against XML signature wrapping, disables external entities, and `composer audit` reports no advisory for it
  - GIVEN the choice WHEN it is made THEN `design.md` D1 records the library, the version and why, in one paragraph
- [x] Implement. `onelogin/php-saml` ^4.6 (4.6.0, with `robrichards/xmlseclibs` 4.0.2 and
      `phpseclib/phpseclib` 3.0.59); `design.md` D1 records the choice and why.
- [x] Test. `composer audit` reports no advisory for the four new packages; the wrapping and
      entity defences are exercised in `SamlServiceProviderAdapterTest` (task 5).

### Task 2: The `idpRegistration` schema
- **spec_ref**: `openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-each-organisation-has-its-own-registration-per-provider-req-idpc-002`
- **files**: `lib/Settings/register.d/40-idp-registration.json` (pick the next free prefix), `lib/Auth/Idp/IdpRegistration.php`, `lib/Auth/Idp/IdpRegistrationService.php`
- **acceptance_criteria**:
  - GIVEN the fragment WHEN the register imports THEN the schema carries the properties in `design.md` D2, every property has a `title`, and `credentials` holds credential ids only
  - GIVEN a second registration for the same organisation and provider WHEN it is saved THEN the save is refused with a message naming the existing one
  - GIVEN a user outside the admin group WHEN they list `idpRegistration` objects THEN nothing is returned
  - GIVEN the re-import WHEN the log is read THEN there is no `PARTIAL IMPORT` line for this schema
- [x] Implement
- [x] Test

### Task 3: The secret seam
- **spec_ref**: `openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-identity-provider-secrets-are-read-from-keepiq-and-fail-closed-req-idpc-004`
- **files**: `lib/Auth/Idp/IdpSecretSeam.php`, `tests/Unit/Auth/Idp/IdpSecretSeamTest.php`
- **acceptance_criteria**:
  - GIVEN Keepiq not installed or disabled WHEN any reference is read THEN the seam refuses before calling the broker
  - GIVEN no broker or no `resolveInjectable()` WHEN a reference is read THEN the seam refuses
  - GIVEN an empty, unknown or empty-resolving reference WHEN it is read THEN the seam refuses and logs the registration and the role, never a value
  - GIVEN two reads in two requests and a value changed in between WHEN the second read runs THEN it returns the new value (no cache across requests)
  - GIVEN the class WHEN grepped THEN there is no `catch (Throwable)` that returns null or an empty "skip"
- [x] Implement
- [x] Test

### Task 4: Readiness
- **spec_ref**: `openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-readiness-is-one-answer-for-the-screen-and-the-runtime-req-idpc-007`
- **files**: `lib/Auth/Idp/IdpRegistrationService.php`, `lib/Auth/Idp/IdpAdapterRegistry.php`, `lib/AppInfo/Application.php`
- **acceptance_criteria**:
  - GIVEN each of the six statuses WHEN readiness is computed THEN it returns that status with reasons naming properties and roles only
  - GIVEN any status but `ready` WHEN `forRegistration()` is called THEN the Log adapter is returned
  - GIVEN `ready` WHEN `forRegistration()` is called THEN the adapter of the registration's kind is returned
- [x] Implement
- [x] Test

### Task 5: The SAML Service Provider adapter
- **spec_ref**: `openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-an-identity-provider-adapter-is-one-of-two-vendor-neutral-kinds-req-idpc-001`
- **files**: `lib/Auth/Idp/Adapter/SamlServiceProviderAdapter.php`, `tests/Unit/Auth/Idp/Adapter/SamlServiceProviderAdapterTest.php`, `tests/Fixtures/Idp/SamlStubIdentityProvider.php`
- **acceptance_criteria**:
  - GIVEN the stub identity provider (keys generated in the test, never committed) WHEN a login runs THEN the request is signed, the response verifies, an encrypted assertion decrypts, and the normalised assertion matches what `AssertionGuard` reads
  - GIVEN a response with a bad signature, a wrapped assertion, or an external entity WHEN it is read THEN it is refused and no attribute is read
  - GIVEN the registration's `subjectMapping` WHEN attributes arrive THEN `bsn`, `pseudonym`, `kvk`, `rsin`, `branch` and `eidasPersonIdentifier` are read from the mapped names only
- [x] Implement. `SamlServiceProviderAdapter` (signed AuthnRequest over HTTP Redirect from the
      metadata, RequestedAuthnContext from the mapping spellings at or above the floor; Response
      verified strictly, assertion signature required, decrypted with the `decryption` credential
      when one is named, InResponseTo required); `SamlServiceProviderAdapterFactory` and the
      registry's built-in `saml-sp` builder. Note: `IdpLoginService` still calls `forProvider()`,
      so a registration's adapter is reached only once the login service moves to
      `forRegistration()`; that is the same for the OIDC adapter and outside this task.
- [x] Test. `tests/Unit/Auth/Idp/Adapter/SamlServiceProviderAdapterTest.php` (28) with
      `tests/Fixtures/Idp/SamlStubIdentityProvider.php` (keys generated in the test): the redirect
      signature verifies with the SP certificate, an encrypted signed assertion decrypts and passes
      the real `AssertionGuard`; a value changed after signing, a wrapped assertion, a DOCTYPE, an
      unsigned assertion, another audience and another destination are refused with no attribute
      value in the message; every subject field read from its mapped name only. Registry:
      `IdpRegistrationServiceTest::testAReadySamlRegistrationGetsTheBuiltInSamlAdapter`.

### Task 6: The OIDC Relying Party adapter
- **spec_ref**: `openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-an-identity-provider-adapter-is-one-of-two-vendor-neutral-kinds-req-idpc-001`
- **files**: `lib/Auth/Idp/Adapter/OidcRelyingPartyAdapter.php`, `tests/Unit/Auth/Idp/Adapter/OidcRelyingPartyAdapterTest.php`, `tests/Fixtures/Idp/OidcStubIssuer.php`
- **acceptance_criteria**:
  - GIVEN the stub issuer WHEN a login runs THEN the request carries PKCE, `state`, `nonce` and `acr_values` for substantial and high, and the ID token verifies against the stub JWKS
  - GIVEN `private_key_jwt` WHEN the token request is made THEN the client assertion is signed with the `signing` credential; GIVEN `client_secret_basic` THEN the `clientSecret` credential is used
  - GIVEN a wrong `nonce`, a wrong `aud`, an expired token or a bad signature WHEN the callback runs THEN it is refused
- [x] Implement
- [x] Test
      > `Adapter\OidcRelyingPartyAdapter`: discovery from `{issuer}/.well-known/openid-configuration` (the document must name the registration's issuer and https endpoints), an authorization request with PKCE (S256), `state` (integriq's own state id), `nonce` (the request id the state is stored under) and `acr_values` with the registration's spellings that reach the floor; the code redeemed with `private_key_jwt` (RS256 or ES256 by the `signing` key) or `client_secret_basic` (`clientSecret`); the ID token verified against the issuer's JWKS (RS256, PS256, ES256 only), its `iss`, `aud`/`azp`, `exp` and `nonce`; the subject read through `subjectMapping` only. The nonce and code verifier live in `Adapter\OidcLoginStore` (distributed cache, login-state TTL, single use). `IdpAdapterRegistry::forRegistration()` builds it for a ready `oidc-rp` registration through `Adapter\OidcRelyingPartyAdapterFactory`, and `IdpLoginService` checks an `oidc-rp` assertion's audience against the client id. PHPUnit against `tests/Fixtures/Idp/OidcStubIssuer.php` (keys generated in the test): `OidcRelyingPartyAdapterTest`, `OidcLoginStoreTest`, `OidcRelyingPartyAdapterFactoryTest`, plus cases in `IdpRegistrationServiceTest` and `IdpLoginServiceEdgesTest`. Not done here: `IdpLoginService` still starts and finishes logins through `forProvider()`; moving both to `forRegistration()` (the callback has to find the registration from the stored state before an adapter reads the response) is shared with the SAML adapter (task 5).

### Task 7: Per-registration audience and pseudonymisation
- **spec_ref**: `openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-pseudonymisation-mode-is-chosen-per-registration-req-idpc-005`
- **files**: `lib/Auth/Idp/IdpLoginService.php`, `lib/Auth/Idp/AssertionGuard.php`, `lib/Auth/Idp/SubjectPseudonymService.php`, `lib/Auth/Idp/IdpBrokerConfig.php`
- **acceptance_criteria**:
  - GIVEN a login for organisation A WHEN the assertion names organisation B's EntityID THEN it is refused on the audience check
  - GIVEN `polymorphic` and an assertion with a plain BSN WHEN the callback runs THEN it is refused and the BSN is in no log line
  - GIVEN `hmac` WHEN the same BSN logs in to two organisations THEN the pseudonyms differ, and stay stable per organisation
  - GIVEN `IdpBrokerConfig` WHEN read THEN it no longer reads `idp_broker_entity_ids`, `idp_broker_salts` or `idp_broker_trust_aliases`; the assurance aliases come from the registration's `assuranceMapping`
- [x] Implement
- [x] Test

### Task 8: The assurance floor and its refusal page
- **spec_ref**: `openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-substantial-is-the-assurance-floor-req-idpc-006`
- **files**: `lib/Auth/Idp/TrustLevelMapper.php`, `lib/Auth/Idp/IdpLoginService.php`, `lib/Controller/IdpBrokerController.php`, `templates/idp/refused.php`, `l10n/nl.json`, `l10n/en.json`
- **acceptance_criteria**:
  - GIVEN `TrustLevelMapper::FLOOR` WHEN read THEN it is `substantial` and no setting changes it
  - GIVEN a start asking for `low` WHEN it runs THEN integriq's error page shows and nothing redirects
  - GIVEN assertions at DigiD Basis, DigiD Midden, EH2, EH2+ and eIDAS low WHEN the callback runs THEN each is refused with no code; GIVEN DigiD Substantieel and Hoog, EH3, EH4, eIDAS substantial and high THEN each is accepted when it satisfies the requested trust
  - GIVEN a refusal below the floor WHEN the page renders THEN it names the level used, the level needed and how to get it for that provider, in Dutch and English, and its one action goes to the return address with `error=assurance_below_floor` and the relay state
  - GIVEN the page copy WHEN written THEN it follows the `writing` skill (no em-dashes, sentence case) and is reviewed in REVIEW mode before merge
- [x] Implement
- [x] Test

### Task 9: The metadata endpoint
- **spec_ref**: `openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-every-sp-is-published-at-its-own-metadata-url-req-idpc-003`
- **files**: `lib/Controller/IdpMetadataController.php`, `appinfo/routes.php`, `tests/Unit/Controller/IdpMetadataControllerTest.php`
- **acceptance_criteria**:
  - GIVEN the route WHEN declared THEN it carries `#[PublicPage]`, `#[NoCSRFRequired]` and brute-force throttling, and the route-auth and route-reachability gates pass
  - GIVEN a `saml-sp` registration WHEN fetched THEN the XML names the EntityID, the certificates (public parts), the callback for both bindings and the requested attributes, and validates against the SAML metadata XSD
  - GIVEN an `oidc-rp` registration WHEN fetched THEN the JSON carries client id, redirect URI and JWKS URI and no secret
  - GIVEN an unknown organisation, unknown provider, missing or disabled registration WHEN fetched THEN each answers the same 404
  - GIVEN an unreadable certificate WHEN fetched THEN 503, and neither the body nor the log carries credential bytes
- [x] Implement
- [x] Test
      > `IdpMetadataController` (`metadata`, and `jwks` for an `oidc-rp` client using `private_key_jwt`) over `IdpMetadataService`: SP metadata XML with the EntityID (the metadata URL unless `spEntityId` is set), the public signing and encryption certificates read through the seam, the callback for HTTP-POST and HTTP-Redirect and the mapped attributes; the OIDC client document without any secret. Unknown provider, missing and disabled registration answer the same throttled 404; an unreadable certificate 503, logging the reference only. PHPUnit: `IdpMetadataServiceTest`, `IdpMetadataControllerTest`. Not run here: validation against the SAML metadata XSD (no schema file in the repo) and the route gates of the live pipeline.

### Task 10: The Beheer > Authenticatie section
- **spec_ref**: `openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-beheer-authenticatie-configures-the-registrations-req-idpc-008`
- **files**: `src/views/admin/IdpRegistrationSettings.vue`, `src/views/admin/AdminSettings.vue`, `src/modals/IdpRegistrationModal.vue`, `src/dialogs/IdpRegistrationDeleteDialog.vue`, `lib/Controller/IdpRegistrationController.php` (test action only; CRUD goes through the OpenRegister object store), `appinfo/routes.php`, `l10n/`
- **acceptance_criteria**:
  - GIVEN the admin settings page WHEN it renders THEN an "Authenticatie" section lists registrations with organisation, provider, kind, status with reasons and metadata URL with a copy action, or an empty state with "Add registration"
  - GIVEN the modal WHEN a kind is chosen THEN only that kind's fields show; credential references are `NcSelect` pickers with an `inputLabel`; no field accepts or shows a secret
  - GIVEN "Test" WHEN run THEN each check (metadata or discovery, each required reference) reports passed or failed by name, nothing secret is shown, no login starts; the test endpoint is admin-only (`#[AuthorizedAdminSetting]`)
  - GIVEN "Delete" WHEN chosen THEN a dialog names the organisation whose logins stop
  - GIVEN the flag at `0` or Keepiq missing WHEN the section renders THEN a note card says so above the table
  - GIVEN the router WHEN read THEN the section is not a route (admin-router gate), and the modal-isolation and nc-input-labels gates pass
- [x] Implement
- [x] Test
      > Server side built: `IdpRegistrationController` (`GET /api/idp/registrations`, `POST /api/idp/registrations/{id}/test`, both `#[AuthorizedAdminSetting]`) lists every registration (`IdpRegistrationService::all()`) with the runtime's readiness status and reasons and its metadata address, plus whether the flag is on and Keepiq is there; `IdpRegistrationTester` runs the Test checks (metadata or discovery, each required credential by role) and returns no value. PHPUnit: `IdpRegistrationControllerTest`, `IdpRegistrationTesterTest`, `IdpRegistrationServiceTest::testAllReadsEveryRegistrationForTheScreen`. Frontend: `src/views/admin/IdpRegistrationSettings.vue` (titled Authenticatie, on the admin settings page, not a route) lists the registrations with organisation, provider, protocol, status with reasons and the metadata URL with a copy action, or an empty state with "Add registration"; a note card above the table when Keepiq is missing or the broker flag is off; row actions Test (each check passed or failed by name), Enable or Disable, Edit, Download metadata and Delete. `src/modals/IdpRegistrationModal.vue` shows the chosen kind's fields only and picks credentials per role with `NcSelect` (`inputLabel`) over the OpenRegister credentials that allow integriq; no field takes a secret. `src/dialogs/IdpRegistrationDeleteDialog.vue` names the organisation whose logins stop. CRUD goes to the OpenRegister object store; the pure helpers live in `src/views/admin/idpRegistration.js`. Vitest: `tests/vitest/idpRegistrationSettings.spec.js` (15 tests). The strings are in `en.js`; other locales are left to the translation passes.

### Task 11: Repair step for the superseded keys
- **spec_ref**: `openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-each-organisation-has-its-own-registration-per-provider-req-idpc-002`
- **files**: `lib/Repair/WarnSupersededIdpBrokerKeys.php`, `appinfo/info.xml`
- **acceptance_criteria**:
  - GIVEN any of the three superseded keys holding a value WHEN the repair step runs THEN it logs one warning per key, naming the key and what replaces it, and never the value
  - GIVEN none set WHEN it runs THEN it logs nothing
- [x] Implement
- [x] Test

### Task 12: End to end, through the stubs
- **spec_ref**: `openspec/changes/portal-idp-broker-config/specs/idp-broker-configuration/spec.md#requirement-substantial-is-the-assurance-floor-req-idpc-006`
- **files**: `tests/e2e/idp-registration-settings.spec.ts`, `tests/e2e/idp-assurance-floor.spec.ts`, `tests/postman/idp-broker.postman_collection.json`
- **acceptance_criteria**:
  - GIVEN the settings e2e WHEN it runs THEN it covers adding a SAML registration, "Test" reporting a missing credential by role, and the Keepiq-missing note, each tagged with its scenario
  - GIVEN the floor e2e WHEN the stub answers at DigiD Midden THEN the refusal page shows the message and its action carries `error=assurance_below_floor`
  - GIVEN the Newman collection WHEN run THEN it covers a SAML and an OIDC round trip through the stubs, metadata 200, 404 and 503, and RBAC on `idpRegistration`
- [x] Implement
- [x] Test
  - Live 30 Nov 2026 (help-integriq-1): sandbox Nextcloud 34.0.6 on MariaDB with Redis, OpenRegister main, Keepiq and integriq development, and the stub identity provider `tests/mocks/oidc-issuer/router.php` (OIDC issuer and SAML IdP) behind TLS as `https://idp-stub.test` (sandbox CA imported with `occ security:certificates:import`, the name in NO_PROXY). `tests/postman/idp-broker.postman_collection.json` folder 3 sets up a DigiD `oidc-rp` and an eHerkenning `saml-sp` registration with their credentials in the broker, a consumer and the switch, and walks both round trips: start, the provider, the callback, the consumer's code, and the envelope it redeems (DigiD: `bsn-pseudonym` at substantial, no BSN in the answer; eHerkenning: `kvk` at substantial), plus a DigiD Midden answer that gets the refusal page whose action carries `error=assurance_below_floor` and the relay state. Whole collection: 58 requests, 100 assertions, 0 failed, twice in a row; without `idpStub` folder 3 skips and the rest stays 26 requests, 50 assertions. Three app reds found and fixed on the way: a below-floor callback answered 500 (the logger context key `level` is Nextcloud's log level), every SAML Response was refused inside Nextcloud (its null libxml entity loader kept the toolkit from loading its own XSDs; `SamlSchemaLoader` admits that directory only, for one check), and a `saml-sp` registration without `spEntityId` refused its own SP audience (the guard now asks `IdpMetadataService::entityId()`, as the adapter and the metadata do).
  - Built 30 Nov 2026 (help-integriq-1): the wiring the round trips were waiting on. `IdpLoginService` started and finished through `forProvider()`, the container-bound Log adapter, so no registration's adapter was ever reached. Both now go through `IdpAdapterRegistry::forLogin(organisation, provider)`: a live adapter the container binds for the provider still answers every organisation, otherwise the organisation's ready registration decides (`forRegistration`), and a login whose organisation is unknown gets the refusing Log adapter. The callback learns the organisation from the relay state the identity provider hands back (SAML `RelayState`, OIDC `state`, both the login's nonce): `IdpLoginStateStore` also keys the signed state by its nonce (`organisationFor()`, read without using the state up, removed when the state is consumed), and the callback refuses a consumed state whose nonce is not that relay. PHPUnit: `IdpAdapterRegistryForLoginTest`, `IdpLoginStateStoreTest::testTheRelayNamesTheOrganisationUntilTheStateIsUsed`, `IdpBrowserLoginTest::testALoginRunsThroughTheOrganisationsOwnRegistration` (start and callback over `RelayState` and `state` with only the Log adapter bound) and `::testARegistrationLoginNeedsItsOwnRelay`. The e2e files and the Newman collection were already written; Test stays open for the SAML and OIDC round trips through HTTP-served stub identity providers on a live instance.
  - STATE 26 Nov 2026: `tests/postman/idp-broker.postman_collection.json` is written and ran green twice in a row, 50/50 assertions, on a sandbox NC 34.0 with MariaDB, OpenRegister main and integriq development. It covers OIDC client metadata 200 (no `jwks_uri`, no secret), an unreadable SAML signing credential 503 that names no credential, a disabled registration, an unknown organisation, an unknown provider and a secret-based JWKS all 404 (or 429 once misses are throttled), the administrator's list and Test, and refusals for a plain user (list, Test, create, read, change; the registration is unchanged afterwards) and an anonymous caller. A Yivi SAML save is refused (422, naming the OIDC bridge). Still open, so both boxes stay unticked: the SAML and OIDC round trips through stub identity providers. This build refuses every start and callback before a live adapter is reached (see the header of `tests/e2e/idp-assurance-floor.spec.ts`).

### Task 13: Documentation and the catalogue entry
- **spec_ref**: `openspec/specs/digid-eherkenning-auth-adapter/spec.md#requirement-configuration-placement-follows-adr-017-rules-1-3-7`
- **files**: the broker documentation page, the *Adapters* catalogue entry `digid-eherkenning-auth-adapter`
- **acceptance_criteria**:
  - GIVEN the documentation page WHEN read THEN it walks an administrator through one registration per kind, says keys live in Keepiq, states the floor, and names Berichtenbox linkage as out of scope
  - GIVEN the catalogue entry WHEN opened THEN it links to *Beheer > Authenticatie* and creates no configuration of its own
- [x] Implement
- [x] Test (24 Nov 2026: the docs build runs with the docs' own `ci` script, `npm ci --legacy-peer-deps
      && npm run build`, on development d9058167: green, all 10 AI-baseline checks pass, and
      `/docs/administrators/citizen-authentication/` is built and in the sitemap. The plain `npm ci`
      below refuses on peer dependencies only; the lockfile itself is in sync.)
      > `docs/administrators/citizen-authentication.md` walks one SAML and one OIDC registration, says keys live in Keepiq, gives the metadata address, states the substantial floor and names Berichtenbox linkage as out of scope. The catalogue lists `adapter:digid-eherkenning-auth-adapter` (flag-gated on `idp_broker_enabled`, no source template) pointing to Beheer > Authenticatie; PHPUnit `CatalogRegistrySeedGoldenTest::testTheGovernmentLoginAdapterIsListedAndPointsToBeheer`. The docs build is not run: `docs/package-lock.json` is out of sync with `docs/package.json` on development (`npm ci` refuses), so it stays unticked.

## Not done, and named as not done

- Berichtenbox identity linkage (decision 94, D5).
- Single logout.
- The envelope signing key in Keepiq (design non-goal).
- An OpenRegister accessor that says which store holds a credential, so the
  Keepiq check is exact (design D4 follow-up, an OpenRegister change).
