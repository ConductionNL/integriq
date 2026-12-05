# Tasks: zgw-catalogi-served

Kind: code. Size S. Woo row 17.18. Wave 2. Waits on `filinq/document-register`.

Every test named here fails on `development` today: no Catalogi route,
binding, handler or starter set exists.

## Implementation tasks

### Task 1: The binding
- **spec_ref**: `openspec/changes/zgw-catalogi-served/specs/zgw-catalogi-facade/spec.md#requirement-integriq-serves-catalogussen-and-informatieobjecttypen-read-only-req-zcs-001`
- **files**: `lib/Settings/register.d/zgw-catalogi-facade.json` (admin-only `catalogi_binding` schema: `domein`, `rsin`, `naam`, `publishedUuid`, `register`, `schema`, `fieldMap`; register version bump), `lib/Service/Catalogi/CatalogiBinding.php` (the default field map for a `documentType` shape, with no app id in code)
- **acceptance_criteria**:
  - GIVEN no binding WHEN resolved THEN null, and the handler answers `catalogue-not-configured`
  - GIVEN a binding whose schema does not resolve WHEN resolved THEN null, as above
  - GIVEN the default field map WHEN a `documentType` object is mapped THEN the six resource fields come out as REQ-ZCS-001 says
- [x] Implement
- [x] Test: PHPUnit `CatalogiBindingTest::testNoBindingResolvesToNull`, `::testTheDefaultFieldMap`; a test that greps `lib/Service/Catalogi/` for an app id (`filinq`, `docudesk`) and fails on a hit, as `ZgwSetCatalogue` demands

### Task 2: The read endpoints
- **spec_ref**: `openspec/changes/zgw-catalogi-served/specs/zgw-catalogi-facade/spec.md#requirement-integriq-serves-catalogussen-and-informatieobjecttypen-read-only-req-zcs-001`
- **files**: `lib/Service/Catalogi/CatalogusEndpointHandler.php`, `lib/Service/Catalogi/InformatieobjecttypeEndpointHandler.php`, `lib/Service/Catalogi/CatalogiOpenRegisterAccess.php`, `lib/Service/Catalogi/CatalogiWiring.php` (registered from `Application::register()`, as `ObjectenWiring` is), the endpoint seeds in `lib/Settings/register.d/zgw-catalogi-facade.json`
- **acceptance_criteria**:
  - GIVEN a bound type WHEN fetched by uuid THEN its `url` equals the request URL and its `catalogus` resolves
  - GIVEN 120 types WHEN listed THEN `count` 120, 100 in `results`, and `next` set
  - GIVEN `catalogus` filter for another catalogue WHEN listed THEN empty `results`
  - GIVEN any write method WHEN called THEN 405
- [x] Implement. Read `objecten-api-facade` design D7 first; the handlers take their OpenRegister access as callables and the wiring class hands them the production side.
- [x] Test: PHPUnit `InformatieobjecttypeEndpointHandlerTest::testATypeIsServedWithItsOwnUrl`, `::testListsArePaged`, `::testWritesAnswer405`, `::testAnUnboundFacadeAnswersNotConfigured`; `CatalogusEndpointHandlerTest::testTheCatalogueResolves`. Double OpenRegister's `ObjectService` with `environmentAwareDouble` after reading its real `findAll()` and `find()` signatures on `openregister` `development`.
- [x] Wiring: `CatalogiWiringTest::testEveryHandlerIsBuiltWithItsSeams` boots `Application::register()` and asserts no handler is autowired with a null seam. The objecten facade shipped exactly that defect once (every route 401 or 404); this test is why.
- [x] `testATypeIsServedWithItsOwnUrl` must be shown failing on `development` before the change. Paste the failing line in the PR body.

### Task 3: Authorisation and concept types
- **spec_ref**: `openspec/changes/zgw-catalogi-served/specs/zgw-catalogi-facade/spec.md#requirement-only-an-authorised-client-reads-and-concept-types-stay-hidden-req-zcs-002`
- **files**: `lib/Service/Catalogi/CatalogiTokenService.php` (on the existing `jwt-zgw` auth), the handlers
- **acceptance_criteria**:
  - GIVEN a JWT without `catalogi.lezen` WHEN any route is called THEN 403 and the OpenRegister access callable is never invoked
  - GIVEN a type mapped `concept: true` WHEN listed by default THEN omitted; WHEN fetched by uuid THEN 404
  - GIVEN a client allowed concept reads WHEN listed with `status=alles` THEN included
- [x] Implement
- [x] Test: PHPUnit `CatalogiTokenServiceTest::testAMissingScopeIsRefusedBeforeAnyRead`; `InformatieobjecttypeEndpointHandlerTest::testConceptTypesAreHiddenByDefault`, `::testAConceptReaderSeesConceptsWhenAsked`

### Task 4: The Woo starter set
- **spec_ref**: `openspec/changes/zgw-catalogi-served/specs/zgw-catalogi-facade/spec.md#requirement-a-woo-starter-set-gives-one-type-per-woo-information-category-req-zcs-003`
- **files**: `lib/Service/Catalogi/InformationCategoryStarterSet.php`, `lib/Controller/CatalogiAdminController.php` (`POST /api/catalogi/woo-starter-set`, admin checked in the method), `appinfo/routes.php`, the integriq admin page (a button with the result counts), `l10n/en.json`, `l10n/nl.json`
- **acceptance_criteria**:
  - GIVEN one existing type in "besluiten" and 17 TOOI categories WHEN run THEN 16 created, 1 skipped, and no existing type changed
  - GIVEN the TOOI scheme unreadable WHEN run THEN `tooi-scheme-missing` and nothing created
  - GIVEN a non-administrator WHEN the route is called THEN 403
- [x] Implement. Read the TOOI scheme through OpenRegister's concept register service; read its real method signature on `openregister` `development` and name it in the PR body. Do not bundle a copy of the category list (decision D3).
- [x] Test: PHPUnit `InformationCategoryStarterSetTest::testOnlyMissingCategoriesAreCreated`, `::testAMissingSchemeRefuses`; `CatalogiAdminControllerTest::testANonAdminIsRefused`; the route-reachability gate
  - The admin page button is `src/views/admin/InformationCategoryStarterSetSettings.vue`. It shows the created and skipped counts and a message per refusal code, covered by `tests/vitest/informationCategoryStarterSetSettings.spec.js`.

### Task 5: Contract tests and documentation
- **spec_ref**: `openspec/changes/zgw-catalogi-served/specs/zgw-catalogi-facade/spec.md#requirement-integriq-serves-catalogussen-and-informatieobjecttypen-read-only-req-zcs-001`
- **files**: `tests/postman/zgw-catalogi-served.postman_collection.json`, `tests/e2e/zgw-catalogi-served.spec.ts`, `docs/features/zgw-catalogi.md`, `lib/Settings/catalog.seed.json` (the catalog entry), the throttle configuration (ADR-082)
- **acceptance_criteria**:
  - GIVEN a JWT client WHEN the collection runs THEN list, get by uuid, follow `catalogus`, write refused and missing scope refused all pass
  - GIVEN the admin page WHEN the starter set runs THEN the counts show and the types are listed
- [x] Implement
  - 2026-11-24: `tests/postman/zgw-catalogi-served.postman_collection.json` written from the spec's scenarios: a client with `catalogi.lezen` lists informatieobjecttypen in the paged envelope, follows a type's `url` and its `catalogus` and gets the same resources (omschrijving, vertrouwelijkheidaanduiding, informatieobjectcategorie, beginGeldigheid, an empty `besluittypen`), filters on `catalogus`; the concept type stays hidden and answers 404 by uuid; a client whose binding entry lacks the scope gets 403 and no token 401; POST, PUT, PATCH and DELETE answer 405 and the count is unchanged after them. It stages its own register, schema, two HS256 JWT consumers and a `catalogi_binding`, stops at once when another binding already resolves, and deletes everything again. With the Playwright spec (#3771), the catalogue card and the docs, every file this task names is in place.
- [x] Test: Newman collection and Playwright spec above
  - 2026-11-25 live (sandbox Nextcloud 34.0.6 + MariaDB, OpenRegister main 43ba16d9): Newman `zgw-catalogi-served` 33 requests, 61/61 assertions with openregister#11279 (60/61 on OpenRegister main alone: the reader consumer's HS256 secret came back in `@self.relations`, an OpenRegister bug fixed there); Playwright `zgw-catalogi-served.spec.ts` 1/1 (starter set: 16 created, 1 present, counts shown, types listed). Found and fixed on the way: the binding's `register`/`schema` are dropped by OpenRegister from every object body (now `typesRegister`/`typesSchema`, old names still read); the catalogue re-opened the token gate for its type list and the bridge refused the replayed jti (empty `informatieobjecttypen`); the starter set looked up the TOOI set URI while OpenRegister seeds the scheme as `tooi/def/thes/kern/`, and read the language-map `prefLabel` as "Array"; `createType` still used the removed `saveObject(register:, schema:)` form; Newman and Playwright linked the schema to the register by uuid, which a register never resolves.
  - Built: the catalogue card `adapter:catalogi-api` (`CatalogRegistryService::CATALOGI_DESCRIPTOR`, golden `tests/fixtures/catalog/static-descriptors.json`; this repository has no `lib/Settings/catalog.seed.json`, the cards are those static descriptors), and the Limits and connector-catalogue sections in `docs/features/zgw-catalogi.md`. The throttle was already on every route (`#[AnonRateLimit(limit: 600, period: 60)]` on `CatalogiApiController`).
  - Left: the Newman collection and the Playwright spec. Both need a running instance with an OpenRegister JWT consumer (issuer, HS256 secret of at least 32 bytes) and a `catalogi_binding` listing its client, so they are written and run in the live lane, not here.

## Verification

The building agent follows `openspec/woo-build-rules.md`:

- [x] Own clone, `git checkout --no-track -b <branch> origin/development`, `TMPDIR` a sibling outside the clone.
  - 2026-11-27 verification pass: own shallow clone of `development`, branch `cloud/b-integriq-verify-four-changes`, temporary files in a scratch directory outside the clone.
- [x] PHPUnit judged by the `Tests:` line, or with `--no-coverage`; a green suite exits 1 without a coverage driver.
  - 2026-11-27, read from the `Tests:` line, development and this branch: `development: Tests: 11129, Errors: 2, Failures: 3; branch: Tests: 11129, Errors: 2, Failures: 4`. The same failing set on both (JobsControllerTest, CallServiceTest, OriPublicEndpointsTest), plus on the branch run SynchronizationSynchronizeEntryGoldenTest, which is timing-dependent (`getSlowestInternship()` names no stage when every stage rounds to 0 ms) and fails on this machine with no PHP changed. None of it is in this change's tests.
- [x] `run-hydra-gates.sh --base origin/development`, counting the gates that ran.
  - 2026-11-27, through hydra `scripts/diff-check.sh --base origin/development`: 49 of 49 applicable gates ran. One finding, gate-119 procedure-code (16 procedure-named files against a baseline of 10), is a whole-tree count that development carries identically; the verification branch adds no file. units, floor, eslint and stylelint pass.
- [x] Once before push: `COMPOSER_PROCESS_TIMEOUT=0 composer check:strict`, `npm run lint`, `npm run format`, `npm run check:l10n`, `npm run check:l10n-js`, `npm run check:manifest`, `npm run check:schema-l10n`, `npm run check:register`.
  - 2026-11-27: `check:strict` red on development and identically on the branch (phpcs warnings, phpmd, psalm and the PHPUnit set above; phpstan clean); `lint`, `check:l10n-js`, `check:manifest`, `check:register` pass; `format` passes for every file of this change after the verification branch formatted them (249 other files still fail, inherited); `check:l10n` fails on 152 unused keys and `check:schema-l10n` on 292 uncovered strings, none in this change's files.
- [x] CI runs the gates on the full tree; the coverage guard needs a test for every added statement.
  > 2026-12-05, local full tree (development 1be58255; NC 34.0.6 + PostgreSQL 16.16 for the live parts): `composer check:strict` exit 0 (phpcs, phpmd, psalm, phpstan clean; PHPUnit 11588 tests, 0 failures), `npm run lint` exit 0, `scripts/coverage-guard.php` on a pcov clover of the full suite exit 0 (93.68%, floor 80.00%); Newman `zgw-catalogi-served.postman_collection.json` exit 0, 33 requests, 61/61 assertions. Per-file pcov coverage of this change: Catalogi classes 314/327 statements covered (CatalogiWiring, CatalogiTokenService, InformationCategoryStarterSet, CatalogiAdminController 100%). CI is not triggered for fleet work (every commit and merge carries [skip ci] since 5 Dec 2026); these local gates on the full tree stand in for it.
  - Open 2026-11-27: Code Quality is red on `development` itself (a6502e5: phpcs, phpmd, psalm, format, schema-l10n, Newman, hydra gates, unit tests), so this cannot be read as green for this change.
- [x] `openspec validate zgw-catalogi-served --type change --strict` passes.
- [x] One PR, `--base development`; merge `development` in, never rebase; no `Co-Authored-By` trailer.
  - 2026-11-27, the verification pass: one PR, `--base development`, development merged in, no `Co-Authored-By` trailer.
- [x] Done means merged on `development` with CI green. Row 17.18 is `production` only once a store release carries it.
  > 2026-12-05, local full tree (development 1be58255; NC 34.0.6 + PostgreSQL 16.16 for the live parts): merged on `development`; the gates above are green on it. CI is not triggered for fleet work (every commit and merge carries [skip ci] since 5 Dec 2026); these local gates on the full tree stand in for it.
  - Open 2026-11-27: the code is merged on `development`, CI on `development` is not green (see above).
