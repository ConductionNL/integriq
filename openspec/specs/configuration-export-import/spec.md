---
status: done
retrofit: true
---

# configuration-export-import Specification

## Purpose


Integriq configurations — Sources, Endpoints, Mappings, Rules, Jobs and
Synchronizations — are stored as OpenRegister objects in the `openconnector`
register and identified locally by UUID. Operators need to move a coherent set
of these objects between environments (development → acceptance → production)
without the in-environment identifiers losing meaning. The
`ConfigurationService` and its per-type `ConfigurationHandlers` serialise a set
of related objects into an OpenAPI-Specification-shaped document where
cross-entity references are expressed as human-readable **slugs**, and re-import
that document into a target environment by resolving slugs back to local UUIDs.

This capability documents the **observed behaviour** of the existing
export/import code as of the 2026-05-24 coverage scan. It is a retrofit spec:
no behaviour is changed. Where observed behaviour is fragile or
security-relevant (slug fallback, credential redaction by substring match), the
requirement Notes record it rather than silently "fixing" it. See ADR-015
(slug-translation contract) and ADR-007 (Source credentials stored plaintext)
for the governing decisions.

## Requirements

### Requirement: REQ-001 — Export a configuration set as a slug-referenced OAS document

The system SHALL export every Integriq entity tagged with a given
configuration id into an OpenAPI-Specification-shaped array under a top-level
`components` key, grouped by entity type (`sources`, `endpoints`, `mappings`,
`rules`, `jobs`, `synchronizations`) and further organised by component label.
Membership is determined by the entity's own `configurations` array containing
the requested configuration id. Before serialisation the system SHALL build
bidirectional id↔slug maps for all eight translatable types so that
cross-entity references in the export are expressed as slugs rather than local
UUIDs/integer ids (see REQ-004).

Notes: `getEntitiesByConfiguration()` returns the same membership set as a flat
slug-indexed map and is the read path the UI uses to preview a configuration;
`exportConfiguration()` is the serialising path. Both rely on
`findByConfiguration()` / `fetchBySchema()` which fetch the whole schema and
filter in PHP (`in_array($configurationId, $configurations, true)`) — there is
no server-side filter pushdown, so export cost is O(all entities of each type),
not O(members). Flagged for future optimisation, not changed here.

#### Scenario: members of a configuration are exported, non-members excluded
@e2e exclude a PHP service rule (exportConfiguration() includes only entities whose configurations array holds the id) with no screen of its own; asserted by PHPUnit

- GIVEN three sources, two endpoints and one mapping whose `configurations` array contains configuration id `cfg-1`
- WHEN `exportConfiguration('cfg-1')` is called
- THEN the returned array contains `components.sources`, `components.endpoints` and `components.mappings` keyed by their slugs
- AND entities not tagged with `cfg-1` are absent

#### Scenario: register/schema targetId is split and slug-translated per half
@e2e exclude a serialisation rule (register/schema targetId split and slug-translated per half on export) with no screen of its own; asserted by PHPUnit

- GIVEN an endpoint with `targetType = "register/schema"` and `targetId = "12/34"`
- WHEN the configuration is exported
- THEN the exported endpoint's `targetId` is `"<registerSlug>/<schemaSlug>"`, with each half translated independently through its register/schema slug map

#### Scenario: an entity without a slug falls back to its UUID as the key
@e2e exclude a serialisation rule (UUID fallback as export key for an entity without a slug) with no screen of its own; asserted by PHPUnit

- GIVEN an entity that has no `slug` field set
- WHEN it is exported
- THEN the export uses the entity's UUID as the slug key, so the export is never keyed by an empty string

### Requirement: REQ-002 — Export every entity transitively reachable from a register

The system SHALL export the dependency closure of a single register: all
endpoints and synchronizations whose `targetId`/`sourceId` reference that
register (optionally filtered by source-side, target-side, or both), plus the
mappings, rules, sources and jobs those endpoints and synchronizations
transitively reference. The system SHALL resolve register/schema id→slug maps
before serialising any entity, and SHALL follow mapping-to-mapping references to
a fixed point so that nested mappings referenced inside other mappings are
included.

Notes: `getEndpointsByTarget()` / `getSynchronizationsByTarget()` match on
`str_starts_with($targetId, $registerId.'/')` or exact equality, so they match
register-level and register/schema-level references but not bare schema
references. `findJobsByArgumentIds()` decodes a string `arguments` field as JSON
before matching — a malformed JSON arguments value silently yields `[]` (no
match), so a job with corrupt arguments is quietly dropped from the export.

#### Scenario: endpoint dependency closure is exported
@e2e exclude a PHP service call (exportRegister() dependency closure over endpoints, mappings and rules) with no screen of its own; asserted by PHPUnit

- GIVEN a register `reg-A` targeted by one endpoint that references an input mapping and two rules
- WHEN `exportRegister('reg-A')` is called
- THEN the export's `components` contains that endpoint, its input mapping, and both rules, each keyed by slug

#### Scenario: synchronizations can be excluded from the closure
@e2e exclude a PHP service flag (exportRegister() with includeSynchronizations = false) with no screen of its own; asserted by PHPUnit

- GIVEN `includeSynchronizations = false`
- WHEN `exportRegister()` is called
- THEN no synchronizations are walked or exported
- AND only endpoint-reachable dependencies appear

#### Scenario: nested mapping references are followed to a fixed point
@e2e exclude a serialisation rule (fixed-point walk of nested mapping references on register export) with no screen of its own; asserted by PHPUnit

- GIVEN a mapping `m1` that references another mapping `m2` in its config
- WHEN the register is exported
- THEN both `m1` and `m2` appear in `components.mappings` because the export loops on newly-discovered mapping ids until none remain

#### Scenario: jobs referencing exported ids are included
@e2e exclude a serialisation rule (jobs included when their arguments reference an exported id) with no screen of its own; asserted by PHPUnit

- GIVEN a job whose `arguments` reference an exported synchronization, endpoint, or source id
- WHEN the register is exported
- THEN that job is included
- AND jobs referencing none of the exported ids are excluded

### Requirement: REQ-003 — Import an OAS document in dependency order

The system SHALL import a configuration document by validating that it contains
a top-level `components` key (throwing `InvalidArgumentException` otherwise),
then delegating each present component group to its handler's `import()` in a
fixed dependency order: sources, mappings, rules, endpoints, synchronizations,
jobs. Each handler SHALL resolve slug references back to local UUIDs (REQ-004),
then upsert the entity — updating the existing object when its slug already
resolves to a local UUID, otherwise creating a new object in the `openconnector`
register under the matching schema.

Notes: The slug→id maps are populated once from the *target* environment by
`resetMappings()` at the start of the import; entities created earlier in the
same import run (e.g. a brand-new source) are NOT re-added to the map, so a
later endpoint referencing a *newly created* source by slug will not resolve and
falls back to leaving the slug verbatim (see REQ-004). This is a known
limitation of the current single-pass map, recorded not fixed. Import performs
no schema validation of the per-entity payload beyond the top-level `components`
check — handler `import()` passes the supplied array straight to `saveObject()`,
so OAS documents from untrusted sources MUST be treated as untrusted input by
the caller.

#### Scenario: missing components key is rejected
@e2e exclude a PHP service guard (InvalidArgumentException from importConfiguration() on a document without components) with no screen of its own; asserted by PHPUnit

- GIVEN an OAS array with no `components` key
- WHEN `importConfiguration()` is called
- THEN an `InvalidArgumentException("OAS must contain a components property")` is thrown
- AND nothing is written

#### Scenario: import follows dependency order
@e2e exclude a storage-order rule (import writes sources before endpoints before synchronizations) with no screen of its own; asserted by PHPUnit

- GIVEN an OAS array containing sources, endpoints and synchronizations
- WHEN it is imported
- THEN sources are written before endpoints and endpoints before synchronizations, so that a slug reference from an endpoint to a source resolves against an already-populated map

#### Scenario: existing slug updates in place
@e2e exclude a storage rule (import of an existing slug updates in place, UUID preserved) with no screen of its own; asserted by PHPUnit

- GIVEN an imported endpoint whose `slug` already exists in the target environment
- WHEN it is imported
- THEN the existing object is updated in place (its UUID preserved) rather than a duplicate being created

#### Scenario: unknown slug creates a new object
@e2e exclude a storage rule (import of an unknown slug creates a new endpoint object) with no screen of its own; asserted by PHPUnit

- GIVEN an imported endpoint whose `slug` does not exist locally
- WHEN it is imported
- THEN a new object is created under the `endpoint` schema

### Requirement: REQ-004 — Translate cross-entity references between ids and slugs

The system SHALL maintain a bidirectional map (`idToSlug` / `slugToId`) for each
of eight types (`endpoint`, `synchronization`, `mapping`, `rule`, `source`,
`register`, `schema`, `job`), rebuilt from the live environment by
`resetMappings()` at the start of every export and import. On export, handlers
SHALL replace local id references with slugs; on import, handlers SHALL replace
slug references with local ids. The translated fields are `targetId` /
`sourceId` (by `targetType`/`sourceType`), `inputMapping`, `outputMapping`,
endpoint `rules[]`, and any nested key inside a rule's `configuration` that
matches an entity-type name or `<type>Id` suffix.

Notes: The verbatim-fallback below means a missing dependency surfaces only
later as a null/dangling FK or a downstream runtime error, never as a
human-readable import-time validation message. ADR-015 records this and proposes
a future pre-import validation pass; this retrofit does not add one.
`RuleHandler::convertIdsToSlugs()` / `convertSlugsToIds()` walk arbitrary nested
arrays and rewrite any key equal to a type name or ending in `<type>Id` whose
value is present in the map — a user-data field that happens to be named like an
entity reference and happens to hold a value colliding with a real id would be
rewritten, an observed aliasing risk recorded not fixed.

#### Scenario: nested rule configuration ids round-trip through slugs
@e2e exclude a data-translation rule (nested rule configuration ids round-trip through slugs) with no screen of its own; asserted by PHPUnit

- GIVEN a rule whose nested `configuration` contains `{"sourceId": 7, "register": 3}` and slug maps `7→"my-source"`, `3→"my-register"`
- WHEN the rule is exported
- THEN the exported configuration contains `{"sourceId": "my-source", "register": "my-register"}`
- AND the inverse holds on import

#### Scenario: register/schema pair round-trips
@e2e exclude a data-translation rule (register/schema pair round-trips through slugs) with no screen of its own; asserted by PHPUnit

- GIVEN a `register/schema` reference `"12/34"`
- WHEN it is exported and then imported into an environment where the register/schema slugs resolve
- THEN the round trip yields the target environment's local `"<registerId>/<schemaId>"`

#### Scenario: unresolvable slug is left verbatim
@e2e exclude a data-translation rule (unresolvable slug written verbatim on import) with no screen of its own; asserted by PHPUnit

- GIVEN an exported slug that does not exist in the target environment's `slugToId` map
- WHEN it is imported
- THEN the reference is left as the verbatim slug string (no exception), producing a dangling reference rather than a hard failure

### Requirement: REQ-005 — Redact source credentials from exported configurations

The system SHALL strip or mask every sensitive value it can detect when exporting any of the six Integriq entity types (Source, Endpoint, Mapping, Rule, Job, Synchronization), via a single shared sensitive-field registry (`SensitiveFieldRegistry`), used identically by every `ConfigurationHandler`.

For Source specifically, the system SHALL continue to strip the following
top-level fields entirely (`unset`, field absent from the export — unchanged
from prior behaviour): `authorizationHeader`, `auth`, `authenticationConfig`,
`authorizationPassthroughMethod`, `jwt`, `jwtId`, `secret`, `username`,
`password`, `apikey`.

For every entity type's `configuration` array (a nested, potentially
multi-level array present on Source, Endpoint, Mapping, Rule, Job, and
Synchronization), the system SHALL walk the array recursively via
`SensitiveFieldRegistry::redactArray()` and replace the value of any key that
matches the registry's sensitive-name pattern
(`token|key|secret|password|passwd|apikey|api[-_]?key|access[-_]?token|bearer|auth|signature|assertion|private[-_]?key|x[-_]?api[-_]?token|client[-_]?secret`,
case-insensitive) OR an exact-match secret header name
(`authorization`, `proxy-authorization`, `cookie`, `set-cookie`) with the
literal placeholder string `***REDACTED***`. Matching applies to the key's own
name (for a dotted key such as `headers.Authorization`, the last dot-segment
is what is matched) and is case-insensitive throughout.

Redaction SHALL be irreversible masking, never encryption or a reversible
transform — the exported document MUST NOT contain enough information to
recover the original secret value.

The exported document for every entity type therefore SHALL NOT contain
plaintext credential values, even though those fields are stored unencrypted
in the live environment (ADR-007). Redaction is the only barrier protecting
these secrets for entity types other than Source, exactly as it already was
for Source alone (see prior Notes on this requirement).

<!-- Previous behavior: only SourceHandler::export() stripped a fixed list of
     top-level fields (authorizationHeader, auth, authenticationConfig,
     authorizationPassthroughMethod, jwt, jwtId, secret, username, password,
     apikey) and sanitised `configuration` keys starting with "headers." whose
     name contained "authorization", "token", "key", or "secret" by ad hoc
     substring match implemented locally in SourceHandler. EndpointHandler,
     MappingHandler, RuleHandler, JobHandler, and SynchronizationHandler
     performed zero redaction — their export() methods only unset `id` and
     `uuid`, so any secret-shaped value in their `configuration` array (e.g.
     a per-Rule inline auth override, or a templated header value on an
     Endpoint) was exported verbatim. There was no shared detection logic;
     CallService's `isSecretKeyName()` pattern (used for CallLog redaction,
     see http-call-engine#REQ-006) was never applied to configuration export. -->

#### Scenario: credential fields are stripped on Source export
@e2e exclude a redaction rule (Source credential fields stripped by SourceHandler::export()) with no screen of its own; asserted by PHPUnit

- GIVEN a Source with `apikey = "live_xyz"`, `secret = "s3cr3t"` and a `configuration` entry `"headers.Authorization" = "Bearer abc"`
- WHEN the Source is exported
- THEN none of `apikey`, `secret`, or `headers.Authorization` appear in the exported array
- AND `headers.Authorization`'s absence is because the top-level exact-match unset() list removes `auth`/`authorizationHeader`, while the nested `configuration.headers.Authorization` key is masked to `***REDACTED***` by the shared registry

#### Scenario: non-sensitive headers are retained
@e2e exclude a redaction rule (non-sensitive Source headers kept by SourceHandler::export()) with no screen of its own; asserted by PHPUnit

- GIVEN a Source with a non-sensitive `configuration` entry `"headers.Accept" = "application/json"`
- WHEN it is exported
- THEN that header is retained unmodified

#### Scenario: an Endpoint with an inline auth override in its configuration is redacted on export
@e2e exclude a redaction rule (EndpointHandler::export() masks configuration.headers.X-Api-Key) with no screen of its own; asserted by PHPUnit

- GIVEN an Endpoint whose `configuration` contains `{"headers": {"X-Api-Key": "live_endpoint_key_123"}}`
- WHEN the Endpoint is exported via `EndpointHandler::export()`
- THEN the exported `configuration.headers.X-Api-Key` value SHALL be `***REDACTED***`
- AND the key `X-Api-Key` itself SHALL still be present (masking, not omission)

#### Scenario: a Rule's nested configuration secret is redacted on export
@e2e exclude a redaction rule (RuleHandler::export() masks a nested configuration Authorization header) with no screen of its own; asserted by PHPUnit

- GIVEN a Rule whose `configuration` contains a nested structure
  `{"action": {"headers": {"Authorization": "Bearer live_rule_token"}}}`
- WHEN the Rule is exported via `RuleHandler::export()`
- THEN `configuration.action.headers.Authorization` SHALL be `***REDACTED***`
  in the exported document, regardless of nesting depth

#### Scenario: a Mapping, Job, and Synchronization with secret-shaped configuration values are all redacted on export
@e2e exclude a redaction rule (Mapping, Job and Synchronization handlers mask configuration.client_secret) with no screen of its own; asserted by PHPUnit

- GIVEN one Mapping, one Job, and one Synchronization, each with a
  `configuration` (or, for Job, its `configuration` field distinct from
  `arguments`) entry named `client_secret` holding a live value
- WHEN each entity is exported via its respective handler
- THEN each exported document's `configuration.client_secret` value SHALL be
  `***REDACTED***`

#### Scenario: exporting every entity type in one configuration produces zero secret-shaped values (regression)
@e2e exclude a redaction regression (exportConfiguration() output holds no seeded secret for any of the six entity types) with no screen of its own; asserted by PHPUnit

- GIVEN a configuration set containing one instance of each of the six entity
  types, each seeded with at least one secret-shaped `configuration` value
  using a different sensitive field name (e.g. `password`, `token`,
  `client_secret`, `apikey`, `Authorization` header, `Cookie` header)
- WHEN `ConfigurationService::exportConfiguration()` is called
- THEN the resulting JSON-serialised export SHALL NOT contain any of the
  seeded plaintext secret values as a substring, for any entity type

#### Scenario: imported entity has no credentials and needs re-entry

- GIVEN an exported entity of any of the six types, imported into a target environment
- WHEN import runs
- THEN the entity object is created/updated with masked/absent credential values
- AND an operator must re-enter credentials in the target environment for the entity to authenticate where applicable
- @e2e exclude covered by `tests/Unit/Service/ConfigurationServiceTest.php::testAnImportedExportCarriesNoCredentialsForAnyEntityType` and `tests/Unit/Service/ConfigurationImportPreviewServiceTest.php::testCredentialsNeedingReentryFlagsStrippedSources` (phpunit); exporting one credentialed entity of each of the six types and importing it into an empty environment writes all six with neither the plaintext secret nor the redaction mask, and the import preview lists a Source without credentials under credentialsNeedingReentry naming the fields to re-enter

### Requirement: REQ-006 — Export a configuration from the UI

The system SHALL expose the existing `ConfigurationService::exportConfiguration()` (REQ-001–REQ-005, unchanged) through a routed `POST /api/configurations/{id}/export` endpoint and a Configuration UI page action, so an operator can download a redacted configuration document without using the API directly. The endpoint SHALL be gated by Integriq's existing `ActionAuthService::requireAction()` (ADR-023) with a new action key `configuration.export`, seeded `["admin"]` in the existing `lib/actions.seed.json`.

Notes: This requirement adds reachability only; it does not change REQ-001–REQ-005's export, slug-translation, or redaction behaviour, including the documented substring-match redaction gap (REQ-005 Notes) and the O(all entities) cost note (REQ-001 Notes).

#### Scenario: Exporting a configuration from the UI produces a redacted downloadable file
@e2e tests/e2e/spec-coverage/configuration-import-export-ui.spec.ts
- GIVEN a configuration group containing a Source with `apikey = "live_xyz"`
- WHEN an operator with the `configuration.export` action permission clicks "Export" on that configuration in the UI
- THEN the browser downloads a JSON file
- AND the file does not contain `apikey`, `secret`, or any other REQ-005 redacted field

#### Scenario: A user without the configuration.export action permission cannot export
- GIVEN a non-admin user whose groups are not mapped to `configuration.export` in the admin-configured action matrix (admins always pass `requireAction()` — documented break-glass behaviour)
- WHEN that user calls the export endpoint
- THEN the request is rejected with `OCSForbiddenException` and no file is produced
- @e2e exclude API-level action-matrix denial (no UI surface for an unmapped user) — covered by PHPUnit `ConfigurationControllerTest::testExportDeniedForUnmappedNonAdmin`

#### Scenario: Exporting what writes into one register from the UI
- GIVEN an operator with the `configuration.export` action permission in the Export configuration dialog
- WHEN they choose "Everything that writes into one register", pick a register and press Export
- THEN integriq reads `GET /api/registers/{id}/export` and the browser saves `register-<slug>.json`
- AND the file holds the endpoints and synchronizations that target that register, with the sources, mappings, rules and jobs they use, with source credentials redacted as in REQ-005
- @e2e exclude covered by `tests/vitest/exportRegisterRun.spec.js::downloads the register export and closes` (vitest) and `tests/Unit/Service/ConfigurationServiceExportRegisterTest.php::testTheRegisterExport` (phpunit); the register scope GETs /api/registers/zaken/export and saves register-zaken.json, and exportRegister() gathers the register's endpoints and synchronizations with the sources, mappings, rules and jobs they use, each through its handler's redacting export

### Requirement: REQ-007 — Preview an import before writing anything

The system SHALL expose a non-mutating `POST /api/configurations/import/preview` endpoint that, given an OAS document, computes and returns the same creates/updates/collisions classification that `importConfiguration()` (REQ-003) would perform, plus the set of unresolved slug references (REQ-004's "left verbatim" case) that would result, WITHOUT calling `saveObject()` on any entity. The preview SHALL mirror the existing import pipeline's slug-resolution semantics — the same per-schema slug maps `ConfigurationService::buildSchemaSlugMaps()` builds over the target environment, and the handlers' reference-field vocabulary (top-level `source_id`/`target_id`, endpoint `targetId`/`inputMapping`/`outputMapping`/`rules[]`, and the nested-configuration `<type>`/`<type>Id` key convention) — rather than inventing new resolution rules. (Adjusted at apply time: the handlers expose no dry-run mode and `resetMappings()` is private, so the preview lives in a dedicated read-only `ConfigurationImportPreviewService` that replicates the maps via the same OR `findAll` reads instead of calling the mutating `import()` path.)

#### Scenario: Preview classifies creates, updates and collisions
@e2e tests/e2e/spec-coverage/configuration-import-export-ui.spec.ts
- GIVEN an OAS document containing one Source whose slug exists in the target environment and one Source whose slug does not
- WHEN `POST /api/configurations/import/preview` is called with that document
- THEN the response lists the existing-slug Source under `updates` and the new-slug Source under `creates`
- AND no Source object is created or modified by the preview call

#### Scenario: Preview surfaces an unresolvable slug reference as a blocking warning
@e2e tests/e2e/spec-coverage/configuration-import-export-ui.spec.ts
- GIVEN an OAS document containing a Rule whose nested configuration references a Source slug that does not exist in the target environment (the REQ-004 "unresolvable slug is left verbatim" case)
- WHEN the import is previewed
- THEN the response's `unresolvedReferences` array contains that Rule's slug and the unresolved field
- AND the import UI marks this as a blocking warning requiring explicit operator acknowledgement before the import can be confirmed

### Requirement: REQ-008 — Import requires explicit confirmation after preview

The system SHALL require a `confirmed: true` flag on `POST /api/configurations/import` and SHALL reject the request with HTTP 400 if it is absent, so that no import write occurs without the caller having first retrieved and (per the UI) displayed a preview. Both the import and preview endpoints SHALL be gated by the existing `ActionAuthService::requireAction()` (ADR-023) with a new action key `configuration.import` seeded `["admin"]` in the existing `lib/actions.seed.json`, and the underlying entity writes SHALL continue to pass through each entity type's existing OpenRegister data-layer authorization unchanged (e.g. Source writes remain admin-only per the `source` schema lock).

#### Scenario: Import without confirmation is rejected
- GIVEN a valid OAS document
- WHEN `POST /api/configurations/import` is called with `confirmed` omitted or `false`
- THEN the response is HTTP 400
- AND no entity is created or updated
- @e2e exclude raw-HTTP 400 guard (the UI always previews first, so this path has no browser surface) — covered by PHPUnit `ConfigurationControllerTest::testImportWithoutConfirmationReturns400` / `testImportWithConfirmedFalseReturns400`

#### Scenario: Confirmed import proceeds and reuses the existing import pipeline unchanged
@e2e tests/e2e/spec-coverage/configuration-import-export-ui.spec.ts
- GIVEN a valid OAS document and `confirmed: true`
- WHEN `POST /api/configurations/import` is called
- THEN the system delegates to the existing `ConfigurationService::importConfiguration()` (REQ-003) unmodified
- AND the response reflects what was actually created and updated

### Requirement: REQ-009 — Imported Sources with redacted credentials are flagged for re-entry

The system SHALL, in both the preview and post-import response, list every imported Source object whose credential fields were stripped by REQ-005's redaction (i.e. every Source in the import document, since export always redacts) under `credentialsNeedingReentry`, naming the fields that require operator re-entry, so the UI can direct the operator to the Source's edit form after import completes.

#### Scenario: A newly created Source from import is flagged for credential re-entry
@e2e tests/e2e/spec-coverage/configuration-import-export-ui.spec.ts
- GIVEN an OAS document containing a Source with no `apikey`/`secret`/`username`/`password` fields (because REQ-005 stripped them on export)
- WHEN the import is confirmed and the Source is created
- THEN the response's `credentialsNeedingReentry` array contains that Source's slug and the list of credential field names it is missing
- AND the created Source object itself contains no credential values, matching the existing REQ-005 "imported source has no credentials and needs re-entry" scenario

### Requirement: credentialRef authentication placeholders pass through export and import unresolved and untranslated (REQ-010)

The system SHALL export and import a Source's
`configuration.authentication.credentialRef` placeholder (the reference
shape `{"credentialId": "<uuid>"}` or `{"credentialName": "<name>"}` used by
the credential broker per `http-call-engine`'s brokered-dispatch
requirements) byte-for-byte unchanged: `SensitiveFieldRegistry::redactArray()`
SHALL NOT redact the `credentialId` or `credentialName` leaf keys (neither
matches `SECRET_NAME_PATTERN` nor `EXACT_MATCH_NAMES`), and REQ-004's
id↔slug translation SHALL NOT rewrite them (its reference-field vocabulary —
`targetId`/`sourceId`/`inputMapping`/`outputMapping`/`rules[]`/nested
`<type>Id` keys — does not include `authentication`). An exported document's
`credentialRef` therefore always carries the SOURCE environment's own
credential id or name verbatim; it is the responsibility of any consumer
that moves the document between environments (see the
`environments-and-promotion` capability) to re-bind it before or during
import into a different environment — `ConfigurationService` and its
handlers themselves perform no environment-awareness or rebinding.

Notes: `ConfigurationImportPreviewService::missingCredentialFields()`
(REQ-009) checks only the fixed `CREDENTIAL_FIELDS` list
(`apikey`/`secret`/`username`/`password`/`jwt`/`authorizationHeader`/
`authenticationConfig`) and has no awareness of `credentialRef` — a
credentialRef-authenticated Source, which never had any of those fields to
begin with, is therefore always reported as "needs re-entry" for all of
them even though nothing was stripped from it. This is a pre-existing,
narrow imprecision in REQ-009's classification (harmless: the operator
re-checks a Source that in fact needs no re-entry) and is not changed by
this requirement; it is recorded here because `environments-and-promotion`
introduces the correctly-scoped `credentialRefsNeedingRebind` classification
specifically to avoid relying on REQ-009 for this case.

#### Scenario: A Source's credentialRef is not redacted on export
@e2e exclude a redaction rule (SourceHandler::export() leaves credentialRef.credentialId unmasked) with no screen of its own; asserted by PHPUnit
- GIVEN a Source whose `configuration` contains `{"authentication": {"credentialRef": {"credentialId": "550e8400-e29b-41d4-a716-446655440000"}}}`
- WHEN the Source is exported via `SourceHandler::export()`
- THEN the exported `configuration.authentication.credentialRef.credentialId` value is unchanged (`550e8400-e29b-41d4-a716-446655440000`), not `***REDACTED***`

#### Scenario: Importing a credentialRef that does not resolve on the target does not block the write
@e2e exclude a storage rule (importConfiguration() writes an unresolvable credentialRef verbatim without throwing) with no screen of its own; asserted by PHPUnit
- GIVEN an OAS document containing a Source with `configuration.authentication.credentialRef.credentialId` set to a UUID that does not correspond to any credential broker entry on the importing environment
- WHEN the document is imported via `importConfiguration()`
- THEN the Source object is created or updated exactly as REQ-003 describes, with the `credentialRef` value written verbatim
- AND no exception is thrown at import time — the dangling reference only surfaces later, when that Source is actually dispatched and `BrokeredCallService` fails to resolve the credential

#### Scenario: credentialRef translation is absent from the id/slug mapping vocabulary
@e2e exclude a data-translation rule (credentialRef.credentialName never rewritten by id/slug translation) with no screen of its own; asserted by PHPUnit
- GIVEN a Source whose `configuration.authentication.credentialRef.credentialName` is set to `"prod-api-key"`
- WHEN the Source is exported and then imported into an environment where a `source`-type or `register`/`schema` slug map entry happens to also be named `"prod-api-key"`
- THEN the `credentialRef.credentialName` value is NOT rewritten by REQ-004's translation (it is not a member of the translated field set), and remains the literal string `"prod-api-key"` on both export and import

### Requirement: A connector built by a party other than the supplier ships as a configuration file (REQ-011)

The system SHALL let a party other than the supplier (an implementation partner, a municipality's own staff) build a connector without writing code, by authoring its Sources, Mappings and Synchronizations on integriq's own editor pages (`src/manifest.json` pages at `/sources`, `/mappings` and `/synchronizations`), and SHALL let that party ship the connector to another instance as one configuration file: exported through `POST /api/configurations/{id}/export` (REQ-006, `appinfo/routes.php:637`, `lib/Controller/ConfigurationController.php:97`, opened from the Marketplace page header in `src/dialogs/ExportConfigurationDialog.vue`) and imported on the receiving instance through the preview and confirm pair (REQ-007 and REQ-008, `appinfo/routes.php:640-641`, `src/dialogs/ImportPreviewDialog.vue`). Authoring, export and import MUST require no change to integriq's code and no release by the supplier. Export and import MUST stay gated by the `configuration.export` and `configuration.import` actions (`lib/actions.seed.json:64-65`, seeded `["admin"]`), and the file MUST carry no credentials (REQ-005), so the receiving admin re-enters them (REQ-009).

Notes: This describes existing behaviour and changes none of REQ-001 to REQ-010. It answers the tender wish for third-party connector authorship (Gemeente Stein W2, requirement 20242), capability row `plt-third-party-connectors`.

#### Scenario: A partner's connector moves to a municipality's instance as a file
- GIVEN a partner admin on instance A authored a Source, a Mapping and a Synchronization that together read a back-office system, and grouped them in one configuration
- WHEN the partner exports that configuration from the Marketplace page
- AND an admin on instance B previews and confirms the import of the downloaded file
- THEN instance B holds the same Source, Mapping and Synchronization, linked by slug
- AND no integriq code or app release was involved
- AND the imported Source is listed under `credentialsNeedingReentry`
- @e2e exclude covered by `tests/Unit/Service/ConfigurationConnectorFileRoundTripTest.php::testAPartnersConnectorMovesToAnotherInstanceAsAFile` (phpunit); exports a Source, Mapping and Synchronization from one instance, previews the file on an empty one (the Source is listed for credential re-entry) and imports it (the Synchronization names its Source and Mapping by slug); two instances cannot be set up in one browser run

#### Scenario: A user without the import action cannot install a connector file
@e2e exclude an HTTP contract (refusal of POST /api/configurations/import and /import/preview for a user not mapped to configuration.import) with no screen of its own; asserted by PHPUnit and Newman
- GIVEN a non-admin user whose groups are not mapped to `configuration.import`
- WHEN that user posts a connector file to the import or preview endpoint
- THEN the request is refused and no Source, Mapping or Synchronization is written

### Requirement: A connector set is shared through OpenRegister's configuration sharing (REQ-CSHR-001)

Integriq MUST hand a connector set it shares to OpenRegister's configuration sharing.
Integriq MUST NOT open a sharing connection of its own to another instance, to GitHub or to a marketplace registry.

#### Scenario: sharing hands the set to OpenRegister
@e2e exclude no screen exists yet in integriq for sharing a connector set (OpenRegister owns the share UI), and the hand-off to its sharing service is a PHP call; asserted by PHPUnit; covered by `tests/Unit/Service/Sharing/ConnectorSetShareableTypeTest.php::testTheListenerContributesTheType` and `tests/Unit/Service/Sharing/ConnectorSetShareableTypeTest.php::testTheTypeHoldsNoHttpClientOrCallService` (phpunit)
- GIVEN an administrator who selects a connector set to share
- WHEN integriq prepares the share
- THEN it passes the set to OpenRegister's sharing service
- AND integriq's own HTTP client makes no outbound call for the share

### Requirement: Sharing a connector set does not need GitHub (REQ-CSHR-002)

Sharing a connector set with another instance MUST work on an instance that has no GitHub token and no route to github.com.

#### Scenario: an instance without GitHub shares a set
@e2e exclude no screen exists yet in integriq for sharing a connector set (OpenRegister owns the share UI), and the absence of github.com requests is a network property; asserted by PHPUnit; covered by `tests/Unit/Service/Sharing/ConnectorSetShareableTypeTest.php::testTheTypeHoldsNoHttpClientOrCallService` (phpunit)
- GIVEN an instance with no GitHub token configured
- WHEN an administrator shares a connector set with a peer instance
- THEN the share completes without any request to github.com or api.github.com

### Requirement: Credentials never travel with a shared set (REQ-CSHR-003)

A shared connector set MUST carry the same redactions as an export.
Secrets MUST be redacted, and a `credentialRef` MUST pass through unresolved.

#### Scenario: a source with a secret is shared
@e2e exclude no screen exists yet in integriq for sharing a connector set (OpenRegister owns the share UI), and the shared payload content is a redaction rule; asserted by PHPUnit; covered by `tests/Unit/Service/Sharing/ConnectorSetShareableTypeTest.php::testASharedSetCarriesNoSecretAndKeepsTheCredentialRef` (phpunit)
- GIVEN a source with a stored API key and a source with a `credentialRef`
- WHEN the connector set is shared
- THEN the shared payload holds no API key value
- AND the `credentialRef` is present unresolved

#### Scenario: the receiver re-enters credentials
- GIVEN a shared set installed on another instance
- WHEN its administrator opens the imported sources
- THEN each source with a redacted credential is flagged for re-entry
- @e2e exclude reuses configuration-export-import REQ-009 coverage
