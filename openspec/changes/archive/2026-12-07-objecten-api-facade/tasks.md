# Tasks: objecten-api-facade

> 🔑 **Pass 2 (#this PR) serves the routes.** Ten of them: six read and four
> write. The table in the PR body is updated route by route and is the honest
> record of what a consumer can reach today. Two things are still NOT true of
> this facade and are named there rather than implied: the geometry search has
> not been run against any spatial engine, and a write is REFUSED while the
> `objecten` kanaal is unwired, because a change nobody is told about is a
> change the rest of the landscape does not have.
>
> Pass 1's note, kept because it is still why those three came first:
>
> 🔑 **This PR builds the three pieces that decide correctness, and no HTTP.**
> The mapping (who a uuid stands for), the token matrix (who may touch it) and
> the record shape (what leaves the building). Each is pure, each is the thing
> a later handler would have to get right anyway, and each fails invisibly if
> it is got wrong — a name-inferred mapping writes into the wrong register, a
> permission check in the wrong order reads a register for an unauthenticated
> caller, and a blocklisted leak guard ships the next OpenRegister field to
> every counterparty in the landscape.
>
> **Which parts of each standard are implemented is stated in the PR body,
> route by route, rather than implied.** Nothing here serves a request yet.

## Implementation tasks

### Task 1: The objecttype mapping and its configuration
- **spec_ref**: `openspec/changes/objecten-api-facade/specs/objecten-api-facade/spec.md#requirement-an-objecttype-is-a-declared-mapping-onto-a-register-and-schema-req-oaf-001`
- **files**: `lib/Settings/integriq_register.json` (the `objecttype` schema), `lib/Service/Objecten/ObjecttypeRegistry.php`
- [x] `ObjecttypeRegistry`: uuid, name, register, schema, allowed versions.
      The mapping is DECLARED — a declaration missing any of the four is
      refused naming it, a second declaration for one uuid is refused rather
      than overwriting (first wins, and the loser is visible), and the uuid is
      the published identity so a reseed does not move it. An empty version
      list means every version, which is a declared default; a list that IS
      present is closed, because answering with a newer version answers a
      different question than the consumer asked.
- [x] The `objecttype` schema, so a declaration has somewhere to live. It
      lives in the fragment `lib/Settings/register.d/objecten-api-facade.json`
      (ADR-037) beside `objecten_token`, both admin-only, three seeded mock
      objects each (design D7).
- [x] Test

### Task 2: The Objecttypen API v2
- **spec_ref**: `openspec/changes/objecten-api-facade/specs/objecten-api-facade/spec.md#requirement-the-objecttypen-api-serves-the-schema-it-stands-for-req-oaf-002`
- **files**: `lib/Service/Objecten/ObjecttypeEndpointHandler.php`, the endpoint seeds
- [x] `ObjecttypeEndpointHandler` and its three routes. The `jsonSchema` is
      RENDERED from the OpenRegister schema at read time, never stored beside
      the objecttype: a stored copy is a second source of truth, and the
      failure is quiet — an administrator edits the schema, the API keeps
      serving last month's shape, a counterparty validates against it and
      writes something the register then refuses. An unreadable schema answers
      an EMPTY object rather than a fabricated one. The register and schema
      NAMES do not go out: the published uuid is the whole of what a consumer
      addresses.
- [x] Test

### Task 3: The Objecten API v2 read path
- **spec_ref**: `openspec/changes/objecten-api-facade/specs/objecten-api-facade/spec.md#requirement-the-objecten-api-reads-objects-in-the-standards-shape-req-oaf-003`
- **files**: `lib/Service/Objecten/ObjectEndpointHandler.php`, `lib/Service/Objecten/ObjectRecordTranslator.php`
- [x] The RECORD SHAPE half: `ObjectRecordTranslator` renders `url`, `uuid`,
      `type` and `record` with the standard's fields, and strips the
      OpenRegister metadata envelope from `record.data`.
      🔴 The leak guard is an ALLOWLIST, not a blocklist: `foreignFieldsIn()`
      names every field outside the standard's vocabulary, so a field added to
      the translator without being added to the vocabulary fails a test rather
      than shipping to every counterparty in a release nobody connects to the
      leak.
- [x] The QUERY half: `type`, `data_attrs`, `date`, `registrationDate`,
      `ordering` and page-based pagination. A list with no `type` is REFUSED,
      not answered with everything — the token carries a permission per
      objecttype, so a list across types would silently answer with only the
      ones this token may see, which is an untruth in the shape of a success.
      A malformed `data_attrs` clause matches NOTHING rather than being
      ignored, and `count` is the TOTAL rather than the page size.
- [x] The geometry search, as a bounding-free haversine over the candidate
      set, so it needs no spatial extension.
      🔴 **RUN AGAINST NO SPATIAL ENGINE.** The arithmetic is exercised in PHP
      against fixed coordinates with no database at all. Its limit is the other
      side of the same coin: on a large register it reads more rows than a
      spatial index would. Both are stated in the handler's docblock and the PR
      body rather than implied by a green suite.
- [x] The query plan read against a seeded register, which the change's own
      verification section asks for and which needs an instance.
  > 2026-11-29, read live (sandbox Nextcloud 34.0.6 + MariaDB 10.11, php -S; OpenRegister main a55c0826, integriq development): a published objecttype over a seeded schema of 4,013 tree objects with GeoJSON points across the Netherlands, read with an `objecten_token`. Captured from the MariaDB general log: one geometry search (`POST /api/v2/objects/search`, 10 km circle) issues ONE read of the objecttype's table, `SELECT t.* FROM oc_openregister_table_<register>_<schema> t WHERE t._deleted IS NULL AND t._archived IS NULL AND (t._status IS NULL OR t._status <> 'draft' OR t._owner = :principal) ORDER BY t._id`, with no geometry predicate. EXPLAIN: `type: index` on PRIMARY, rows 3,949 (all), `Using where`. So every search reads every row, as the handler's docblock says; nothing spatial is assumed. The SQL itself takes 8 ms. The request takes 0.75-0.88 s (17 hits at 10 km, 450 at 50 km, 0 at 1 km) because OpenRegister renders all 4,013 objects before the PHP distance filter. A `GET /api/v2/objects?type=...&pageSize=20` list costs the same 0.72-0.85 s, because the page is cut in PHP after the full read. This is over the 100 ms API budget on this stack (php -S is not the reference stack). The follow-up is to push the page, and a bounding box for the circle, into the OpenRegister read. It is logged in PERF-HANDOFF, not built here.
- [x] Test, including the leak guard AND a control proving the guard reports a foreign field rather than reporting nothing whatever it is given.

### Task 4: The Objecten API write path
- **spec_ref**: `openspec/changes/objecten-api-facade/specs/objecten-api-facade/spec.md#requirement-a-write-lands-in-openregister-and-announces-req-oaf-004`
- **files**: `lib/Service/Objecten/ObjectEndpointHandler.php`, `lib/Service/NotificatiesPublisher.php`
- [x] `ObjectWriteHandler`: create, replace, partial update and delete, all
      through OpenRegister's object service so validation, audit, versioning,
      RBAC and multitenancy apply unchanged, with the token's PRINCIPAL on
      every write. A PATCH MERGES — sending one through the replace path drops
      every field the caller did not mention and the response looks like a
      successful update.
      🔴 **A write that cannot announce is REFUSED with 503, not performed.**
      The requirement pairs writing and announcing in one sentence because they
      are one contract: an object that changed without an announcement is an
      object the landscape does not know changed. A loud temporary refusal
      beats a quiet permanent divergence.
- [x] Wiring the announcer. `EventService::publishNotificatiesAction()` does
      not exist; the announcer is `EventService::emitCloudEvent()` through
      `OpenRegisterObjectenGateway::announce()` (design D7), so a subscription
      with a notifications action carries the change to a Notificaties API.
- [x] Test (`tests/Unit/Service/Objecten/ObjectenWriteTest.php`, and
      `ObjectenWiringTest::testACreateIsWrittenAsThePrincipalAndAnnounced`
      through the registered factories)

### Task 5: Tokens with a permission per objecttype
- **spec_ref**: `openspec/changes/objecten-api-facade/specs/objecten-api-facade/spec.md#requirement-a-token-carries-a-permission-per-objecttype-req-oaf-005`
- **files**: `lib/Service/Objecten/ObjectenTokenService.php`, the token schema, the credential broker resolver
- [x] `ObjectenTokenService`, the whole matrix. 🔴 FAIL-CLOSED ORDERING is
      the point: the token is resolved BEFORE an objecttype is looked up and
      before any register is touched, because a lookup that happens first is a
      lookup an unauthenticated caller caused — a timing oracle whether or not
      the answer comes back. 401 no token or unknown token, 404 unknown
      objecttype, 403 refused objecttype, 403 read-token-writing.
      The key is resolved through the broker by REFERENCE and compared with
      `hash_equals`; a declaration carrying a literal `key`, `secret` or
      `token` is refused, because the way a key reaches a configuration export
      is somebody pasting it into the configuration.
      🔑 NAMED, not hidden: the 404/403 split means a VALID token can
      enumerate which objecttypes an instance publishes. That is the
      standard's shape and what interoperability needs; it is asserted in a
      test so the consequence is visible rather than incidental.
- [x] Test: scoped-to-one refused on a second, read token refused a write,
      six malformed `Authorization` headers refused, the scheme matched
      case-insensitively and the key exactly, an unresolvable credential
      authenticating nobody, and a refusal that does not echo the key it
      refused.
- [x] The log assertion. The request path has a logger since the seams were
      wired: `ObjectenWiringTest::testNoKeyMaterialReachesTheLogWhenTheBrokerRefuses`
      makes the broker throw a message quoting the reference and the key; the
      request is refused, a warning is logged, and neither appears in it.

### Task 5b: Every seam wired (design D7)
- [x] `ObjectenOpenRegisterAccess` answers all six seams, `OpenRegisterObjectenGateway` builds the handlers with them; `ObjectenWiring`
      registers the facade services with them, called from
      `Application::register()`. The read seam carries the token's principal.
- [x] Test (`tests/Unit/Service/Objecten/ObjectenWiringTest.php`: builds the
      controller from the registered factories over a fake OpenRegister; red
      on development because nothing registered the seams)

### Task 6: Declaration, throttling, catalog entry, docs
- **spec_ref**: `openspec/changes/objecten-api-facade/specs/objecten-api-facade/spec.md#requirement-a-leaf-app-declares-the-objecttypes-it-publishes-req-oaf-006`
- **files**: the endpoint declaration reader, the throttle configuration (ADR-082), `lib/Settings/catalog.seed.json`, Dutch and English strings, docs
- Throttling is in place and asserted: every one of the ten routes carries
  Nextcloud's `AnonRateLimit` (600 a minute to read, 120 to write),
  `ObjectenWiringTest::testEveryRouteIsThrottled`. It counts per client
  address, not per token. The declaration reader, catalogue entry, docs and
  the e2e and Newman runs are still open.
- Declaration reader DONE (design D8): a leaf app ships
  `lib/Settings/objecttypes.json`; `ObjecttypeDeclarationReader` reads it
  from every enabled app and the gateway loads the declared objecttypes
  after the configured ones (configured wins, the losing declaration is
  refused and logged with the app's name). Test:
  `tests/Unit/Service/Objecten/ObjecttypeDeclarationReaderTest.php` (real
  files on disk, real gateway and registry; red on development, the gateway
  took no declarations). The dossiq half is drafted for Ruben in
  `for-ruben/dossiq-declare-objecttypes.md`.
- Catalogue entry DONE: one adapter card `adapter:objecten-api` in
  `CatalogRegistryService::collectStaticDescriptors()`, always available,
  standards Objecten API 2 and Objecttypen API 2. The task named
  `lib/Settings/catalog.seed.json`, which does not exist: catalogue cards are
  collected by `CatalogRegistryService` and written by the
  `MaterializeCatalogItems` repair step. Test:
  `CatalogRegistryServiceTest::testTheObjectenApiIsOneAdapterCard` (red on
  development; the written card validated against the `catalog_item` schema).
- Docs DONE: `docs/features/objecten-api.md` and a row in
  `docs/features/README.md`. The e2e and Newman runs are still open (they
  need an instance).
- [x] Implement (throttling, the declaration reader, the catalogue card and the docs are each DONE above; the runs belong to Test)
- [x] Test (`tests/e2e/objecten-api-facade.spec.ts`, Newman over the two APIs)
  - 2026-11-25 live (sandbox Nextcloud 34.0.6 + MariaDB, OpenRegister main 43ba16d9 with openregister#11281): Playwright `objecten-api-facade.spec.ts` 5/5, Newman folder 16a 34 requests, 44/44 assertions. Found and fixed: OpenRegister drops `register`/`schema` from an object body, so a configured objecttype never stored them (now `objectsRegister`/`objectsSchema`, old names still read; leaf-app `objecttypes.json` keeps `register`/`schema`); a token's key was resolved with no acting user, so a sessionless counterparty never got past the broker (now read as the token's principal, from an organisation credential; the broker's tenant-filtered lookup is openregister#11281); a record's `url` was the bare host; the runs linked schemas to registers by uuid, read `jsonSchema` off the objecttype instead of its version, expected 403 for an unknown type (REQ-OAF-005 says 404), omitted `type` on the detail routes and declared no `geometry` property.
  - Written, not yet run (they need the live instance): `tests/e2e/objecten-api-facade.spec.ts` covers the five scenarios the spec names for it, every counterparty call in a request context with an empty storage state; Newman folder "16a — Objecten and Objecttypen API" in `tests/postman/integriq.postman_collection.json` walks the objecttype reads, the token matrix, create, read, `data_attrs`, the geometry search, partial update and delete, and cleans up.

- [x] An objecttype is served with its declared `dataClassification` and `namePlural` (default `open` and the name); a classification outside the standard's four refuses the declaration. Found by dossiq's permit declaration (plate and address were served as `open`).
  > 2026-12-07 (b-integriq): `ObjecttypeRegistry::DATA_CLASSIFICATIONS`, `ObjecttypeEndpointHandler::render()`; test `tests/Unit/Service/Objecten/ObjecttypeDataClassificationTest.php`.

## Verification

- [x] `openspec validate objecten-api-facade --strict` passes
- [x] PHPUnit run in the container, exit code read rather than the summary line
  > 2026-11-30 (help-integriq-1), sandbox on integriq development 9ba49ac6: `vendor/bin/phpunit` exit 0 (11472 tests, 8 skipped); the facade's own tests (`--filter 'Objecten|Objecttype'`) exit 0, 193 tests.
- [x] The geometry search query plan read against a seeded register, not assumed
  > 2026-11-29: read live, see task 3 (full index scan on PRIMARY, 8 ms SQL, ~0.8 s render at 4,013 rows).

## Cross-repo follow-ups

- [x] Tell dossiq to declare its `caseObject` types as objecttypes and delete the controller answering today; the task sits in dossiq's `competitor-parity-2026-09`
  > 2026-11-30: dossiq's proposal named the half but its tasks.md had no task; added as task 27 of `competitor-parity-2026-09` (dossiq#7515, merged), pointing at `lib/Settings/objecttypes.json` and `docs/features/objecten-api.md`.
- [x] Re-point register row 12.3 at this change; the openregister lane already moved the owner
  > 2026-11-30: not done here. `procest/_gaps/gap-register.md` is not on ConductionNL/market-intelligence `main`; it lives only on that repo's unmerged `gap-register` / `chore/parity-index-*` branches, which belong to the parity lane. The row's new owner is recorded in dossiq's `competitor-parity-2026-09` proposal ("12.3 moved owner again"); re-point the row when the register lands on main.
  > 2026-12-07 (integriq-p1): nothing left to re-point. On the newest branch that carries the register, ConductionNL/market-intelligence `chore/parity-index-2026-09-26-owners` (20b21088), row 12.3 already names owner `integriq` and change `integriq/objecten-api-facade` (`procest/_gaps/gap-register.md` line 154, generated from `tools/build-gap-register.py`). The register never reached that repo's `main`; landing those parity branches is the parity lane's call, not this change's.
