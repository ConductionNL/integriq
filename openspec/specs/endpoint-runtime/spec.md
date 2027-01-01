---
status: in-progress
retrofit: true
---

# Endpoint Runtime Dispatch

## Purpose

Integriq exposes configurable endpoints under `/api/endpoint/{path}`. At
request time the runtime resolves the path to a registered endpoint, applies
CORS, optionally short-circuits "simple" schema CRUD, and otherwise runs the
full request pipeline — condition checks, before/after rule processing, and
dispatch to either an OpenRegister register/schema (object CRUD) or an external
Source (proxy via CallService). This capability describes the **observed
behaviour** of the endpoint dispatch + caching + request/response normalisation
layer (`EndpointsController`, `EndpointService` dispatch methods, and
`EndpointCacheService`) as it exists today. It is a retrofit spec: the code
already exists, and these REQs document it. Target resolution follows the
polymorphic `targetType` / `targetId` contract in ADR-008. Rule processing
itself is specified separately under the `rule-pipeline` capability.

**OpenSpec changes**
- [`vng-klantinteracties-adapter`](../../changes/archive/2026-07-12-vng-klantinteracties-adapter/) _(archived 2026-07-12)_ — added two dialect-agnostic dispatch behaviours: an absolute self-URL / HAL `_links` output helper (REQ-EP-006) and PUT-all-mandatory vs PATCH-partial enforcement (REQ-EP-007), consumed by the VNG Klantinteracties adapter and reusable by future VNG dialects.
- [`ori-public-serving`](../../changes/archive/2026-11-29-ori-public-serving/) _(archived 2026-11-29)_ — adds a declarative id-fetch guard (REQ-EP-010): a single-object GET can now re-check the fetched object against an Endpoint's declared fixed filter set and return 404 on a mismatch, closing the gap where `getObjects()`'s id-branch previously bypassed every filter. Generic (any Endpoint may opt in); first consumer is the ORI 1.4 public-serving Endpoints reproducing decidesk's discriminator/lifecycle gates.

## Requirements

### Requirement: Endpoint Management UI (REQ-EP-UI-001)

Integriq MUST provide an Endpoints section in its SPA where administrators can
browse, create, edit, and delete endpoint configurations. This requirement covers
the observable browser UI behaviour — navigation, list rendering, and CRUD modals.

#### Scenario: endpoints list page mounts and shows navigation item

@e2e tests/e2e/spec-coverage/endpoint-runtime.spec.ts
- GIVEN an authenticated admin visits the integriq app
- WHEN they navigate to the Endpoints section via the sidebar nav or direct URL
- THEN the Endpoints index page renders inside the app-content area with content visible

#### Scenario: Add Endpoint button opens the creation modal

@e2e tests/e2e/spec-coverage/endpoint-runtime.spec.ts
- GIVEN the Endpoints index page is loaded
- WHEN the user clicks the "Add Endpoint" button
- THEN a modal/dialog opens containing the endpoint creation form

#### Scenario: Endpoint detail page renders for an existing endpoint

@e2e tests/e2e/spec-coverage/endpoint-runtime.spec.ts
- GIVEN at least one endpoint exists in the system
- WHEN the user clicks on an endpoint row or card in the Endpoints list
- THEN the endpoint detail view renders without error

#### Scenario: Endpoints logs sub-page mounts

@e2e tests/e2e/spec-coverage/endpoint-runtime.spec.ts
- GIVEN an authenticated admin
- WHEN they navigate to the Endpoint logs page
- THEN the logs page mounts and renders the app-content area

### Requirement: Generic Path Dispatch and CORS (REQ-EP-001)

The system MUST expose a public generic dispatcher at
`/api/endpoint/{_path}` that resolves the request path and HTTP method to a
single registered endpoint via the endpoint cache, returning HTTP 404 when no
endpoint matches and HTTP 409 when the path/method is ambiguous (multiple
matches). On a match it MUST route to the simple fast-path or the full
`EndpointService` pipeline, convert the response to XML when the `Accept` header
requests `application/xml`, and apply CORS via `corsAfterController`. The system
MUST also provide a CORS preflight (`OPTIONS`) response carrying the configured
allowed methods, headers, max-age, and `Access-Control-Allow-Credentials: false`.


#### Scenario: single matching endpoint is routed with CORS

- **GIVEN** a request to `/api/endpoint/{path}` whose path+method match exactly
  one registered endpoint
- **WHEN** `handlePath` runs
- **THEN** the request is routed to that endpoint and a CORS-decorated response
  is returned.
- @e2e exclude covered by `tests/Unit/Controller/EndpointsControllerHandlePathTest.php::testTheServedAnswerIsConvertedAndGetsItsHeaders` (phpunit); backend behaviour with no browser surface

#### Scenario: no matching endpoint returns 404

- **GIVEN** a request whose path+method match no endpoint
- **WHEN** `handlePath` runs
- **THEN** the response is HTTP 404 with a localised "No matching endpoint"
  message.
- @e2e exclude covered by `tests/Unit/Controller/EndpointsControllerHandlePathTest.php::testNoMatchAndAnAmbiguousMatchAreRefused` (phpunit); backend behaviour with no browser surface

#### Scenario: ambiguous match returns 409

- **GIVEN** a request whose path+method match more than one endpoint
- **WHEN** the cache service raises the ambiguity exception
- **THEN** `handlePath` returns HTTP 409 as a problem document with a fixed
  sentence; the conflicting endpoint names are logged, never returned to the
  caller (ADR-050).

- @e2e exclude covered by `tests/Unit/Controller/EndpointsControllerHandlePathTest.php::testNoMatchAndAnAmbiguousMatchAreRefused` (phpunit); backend behaviour with no browser surface

#### Scenario: XML Accept header converts the response

- **GIVEN** a matched JSON response and a request `Accept: application/xml`
  header
- **WHEN** `handlePath` finishes
- **THEN** the response is converted to an `XMLResponse` preserving status and
  headers.
- @e2e exclude covered by `tests/Unit/Controller/EndpointsControllerHandlePathTest.php::testTheServedAnswerIsConvertedAndGetsItsHeaders` (phpunit); backend behaviour with no browser surface

#### Scenario: OPTIONS preflight carries configured CORS headers

- **GIVEN** an `OPTIONS` preflight request
- **WHEN** `preflightedCors` runs
- **THEN** the response carries the configured Allow-Methods / Allow-Headers /
  Max-Age and `Access-Control-Allow-Credentials: false`.
- @e2e exclude covered by `tests/Unit/Controller/EndpointsControllerTest.php::testPreflightedCorsEchoesTheOriginAndAdvertisesTheConfiguredPolicy` (phpunit); backend behaviour with no browser surface

**Notes:**
- `getPathParameters` (controller) and `buildPaginationUrl` are helpers of this
  dispatch path; the latter builds absolute next/previous URLs from the request
  protocol+host.
- `handlePath` carries `@NoAdminRequired @NoCSRFRequired @PublicPage` docblock
  annotations; the endpoint's own authentication is enforced by an
  `authentication` rule in the rule pipeline, not by the controller.

### Requirement: Simple-Endpoint Fast Path (REQ-EP-002)

The system MUST detect "simple" endpoints — those targeting a single
register/schema with no rules, conditions, input/output mappings, or
configurations and using a standard HTTP method — and serve them directly via
the OpenRegister mapper, bypassing the full rule pipeline. The fast path MUST
parse the composite `targetId` (`"{registerId}/{schemaId}"`), validate both
parts are numeric (HTTP 500 on misconfiguration), and map GET (single/collection
with pagination) to the mapper's read operations. Only GET takes the fast path:
a write (POST, PUT, PATCH, DELETE) must go through the full pipeline, so it
passes OpenRegister's RBAC layer, and the fast path itself answers HTTP 405 to
any method other than GET.


#### Scenario: simple endpoint bypasses the full pipeline

- **GIVEN** an endpoint with no rules/conditions/mappings/configurations,
  `targetType` `register/schema`, and a standard method
- **WHEN** `isSimpleEndpoint` is evaluated
- **THEN** it returns true and the request bypasses `EndpointService`.
- @e2e exclude covered by `tests/Unit/Controller/EndpointsControllerHandlePathTest.php::testASimpleEndpointTakesTheFastPath` (phpunit); backend behaviour with no browser surface

#### Scenario: simple GET collection is paginated

- **GIVEN** a simple GET collection request
- **WHEN** `handleSimpleSchemaRequest` runs
- **THEN** objects are returned paginated with `count`, `results`, and
  `next`/`previous` links where applicable.
- @e2e exclude covered by `tests/Unit/Controller/EndpointsControllerSimplePathTest.php::testACollectionAnswersCountResultsAndPageLinks` (phpunit); backend behaviour with no browser surface

#### Scenario: a write never takes the fast path

- **GIVEN** an endpoint that would otherwise be simple, and a POST request
- **WHEN** `isSimpleEndpoint` is evaluated
- **THEN** it returns false and the request runs through the full pipeline
- AND the fast path itself, if it is handed a write method, answers HTTP 405
- @e2e exclude covered by `tests/Unit/Controller/EndpointsControllerSimplePathTest.php::testAWriteMethodNeverTakesTheFastPath` and `::testTheDispatchRefusesAWriteMethod` (phpunit); backend behaviour with no browser surface

#### Scenario: misconfigured targetId returns 500

- **GIVEN** a simple endpoint with an empty or non-numeric `targetId`
- **WHEN** the fast path runs
- **THEN** it logs the misconfiguration and returns HTTP 500 with a descriptive
  error.
- @e2e exclude covered by `tests/Unit/Controller/EndpointsControllerSimplePathTest.php::testAMisconfiguredTargetAnswersFiveHundred` (phpunit); backend behaviour with no browser surface

#### Scenario: a delete without an id returns 400

- **GIVEN** a DELETE request to a register/schema endpoint without an `id` path parameter
- **WHEN** the full pipeline handles it
- **THEN** it returns HTTP 400 "No id given to delete" and no object is deleted
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceSchemaRequestTest.php::testADeleteWithoutAnIdAnswersBadRequestAndLeavesTheAmendedResponse` (phpunit); backend behaviour with no browser surface

### Requirement: Full Pipeline and Target Dispatch (REQ-EP-003)

For non-simple endpoints the system MUST run the full request pipeline:
evaluate endpoint `conditions` (returning HTTP 400 with offending fields when
they fail), build a `FlowToken` request envelope, process "before" rules,
dispatch on `targetType` — `register/schema` to OpenRegister object CRUD
(`handleSchemaRequest` / `getObjects`) or `api` to an external Source proxied
through `CallService` (`handleSourceRequest`) — then process "after" rules and
return the response with a method-appropriate status code (POST→201,
DELETE→204, otherwise 200, or a configured `defaultStatusCode`). An endpoint
with neither a schema nor a source target MUST raise an error.


#### Scenario: register/schema target runs full CRUD pipeline

- **GIVEN** an endpoint with `targetType` `register/schema`
- **WHEN** `handleRequest` runs
- **THEN** before-rules run, the schema CRUD operation is dispatched via the
  OpenRegister mapper, after-rules run, and the response carries the
  method-appropriate status code.
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceDispatchTailTest.php::testEveryCaseMatchesTheGoldenFile` (phpunit: a register/schema endpoint dispatches POST, PUT, PATCH and DELETE to the mapper, runs the after-rules on the answer and answers 201, 200 or 204 by method, and an after-rule refusal or a configured default status replaces it) and `tests/Unit/Service/EndpointAuthenticationClosesTest.php::testACallerWithoutAKeyIsRefusedBeforeTheTarget` (phpunit: the before-rules run first and a refusal stops the target)

#### Scenario: api target is proxied to the Source

- **GIVEN** an endpoint with `targetType` `api`
- **WHEN** `handleRequest` runs
- **THEN** the request is proxied to the referenced Source via `CallService`
  and the source's response body and status code are returned.
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceMessageValidationTest.php::testAProxiedAnswerCarriesNoUpstreamSecrets` and `tests/Unit/Service/EndpointServiceMessageValidationTest.php::testAProxiedSourceErrorIsPassedThrough` (phpunit); an endpoint with targetType api and targetId source-1 dispatches through CallService::call() and answers the source's status (200, or its 404) with the source's body; backend behaviour with no browser surface

#### Scenario: failed conditions return 400 with no dispatch

- **GIVEN** an endpoint whose `conditions` fail for the incoming request
- **WHEN** `checkConditions` runs
- **THEN** `handleRequest` returns HTTP 400 with the list of offending fields
  and no target dispatch occurs.
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceHandleRequestGoldenTest.php::testEveryRequestMatchesTheGoldenFile` (phpunit); golden case conditions-refuse answers 400 'The following parameters are not correctly set' with fields ['q may not be zoek'] and records an empty collaborator trace (no source find, no call, no trace persisted), while conditions-pass records the source call

#### Scenario: endpoint with no target raises an error

- **GIVEN** an endpoint with neither schema nor source target
- **WHEN** `handleRequest` runs
- **THEN** an exception "Endpoint must specify either a schema or source
  connection" is thrown.
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTest.php::testAnEndpointThatOnlyStartsAFlowAnswersTheRun` (phpunit); without a target and without a flow run the dispatch throws 'Endpoint must specify either a schema or source connection'

#### Scenario: an endpoint that only starts a flow answers the run

- **GIVEN** an endpoint with neither schema nor source target whose
  `before`-phase `flow` rule ran its flow to the end
- **WHEN** `handleRequest` runs
- **THEN** it answers HTTP 200 with `{"status": "completed"}` instead of
  the no-target error (a webhook that starts a flow, buildiq REQ-BQTR-003)
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTest.php::testAnEndpointThatOnlyStartsAFlowAnswersTheRun` (phpunit); backend behaviour with no browser surface

#### Scenario: GET for missing object id returns 404

- **GIVEN** a GET request for a single object id that does not exist
- **WHEN** `getObjects` runs
- **THEN** it sets status 404 and returns a "not found" payload.
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceSchemaRequestTest.php::testExpandOnASingleObjectAndNotOnAnError` (phpunit); GET things/missing answers 404 with error 'not found'

**Notes:**
- **Information disclosure (flagged):** the `handleRequest` top-level
  `catch (Exception)` returns the full `$e->getTrace()` in the HTTP 400 response
  body. Stack traces in client-facing responses leak internal paths and call
  structure (OWASP A05:2021). Documented as observed; recommended for follow-up.
- `handleSchemaRequest` maps OpenRegister `ValidationException` /
  `CustomValidationException` to the mapper's validation-response handler;
  other exceptions re-throw to the `handleRequest` catch.
- `getRuleById` (lookup helper used by the dispatch + rule path) returns null on
  any lookup exception (logged), silently dropping unresolvable rule ids.
- `generateEndpointUrl` resolves the public URL of an object by finding a GET
  endpoint whose `targetId` matches the object's `register/schema`.

### Requirement: Endpoint Resolution Cache (REQ-EP-004)

The system MUST cache the registered endpoint set to avoid an OpenRegister
query on every request. Resolution (`findByPathRegex`) MUST filter cached
endpoints by compiled `endpointRegex` and method; on a cache miss it MUST
refresh once and retry (single retry, no infinite recursion). The cache MUST be
layered: a request-lifetime in-memory copy plus a distributed cache with a
1-hour TTL, with a fall-back to a direct OpenRegister query when the cache
errors. The system MUST provide explicit `refreshCache`, `clearCache` (invoked
on endpoint create/update/delete), regex compilation (`createEndpointRegex`),
and a `getCacheStats` diagnostics method.

@e2e exclude backend cache internals — covered by Newman/PHPUnit, not browser UI

#### Scenario: populated cache resolves without an OR query

- **GIVEN** a populated cache
- **WHEN** `findByPathRegex` is called
- **THEN** the matching endpoint is resolved from cache without an OpenRegister
  query.
- @e2e exclude covered by `tests/Unit/Service/EndpointCacheServiceTest.php::testACachedRowResolvesWithoutAskingOpenRegisterAndBecomesAnEntity` (phpunit); backend behaviour with no browser surface

#### Scenario: cache miss refreshes once and retries once

- **GIVEN** an empty cache and a path that should match
- **WHEN** `findByPathRegex` finds no match on the first pass
- **THEN** it refreshes the cache once and retries exactly once before returning
  null.
- @e2e exclude covered by `tests/Unit/Service/EndpointCacheServiceTest.php::testNoMatchRefreshesOnceAndThenGivesUp` (phpunit); backend behaviour with no browser surface

#### Scenario: multiple cached matches throw ambiguous-routing

- **GIVEN** a path that matches more than one cached endpoint
- **WHEN** `findByPathRegex` runs
- **THEN** it throws an ambiguous-routing exception listing the matching
  endpoint names.
- @e2e exclude covered by `tests/Unit/Service/EndpointCacheServiceTest.php::testAnAmbiguousRouteIsRefusedNamingTheEndpoints` (phpunit); backend behaviour with no browser surface

#### Scenario: distributed cache error falls back to direct query

- **GIVEN** the distributed cache raises an error
- **WHEN** `getAllEndpoints` runs
- **THEN** it logs a warning and falls back to a direct OpenRegister query via
  `fetchEndpointsFromOr`.
- @e2e exclude covered by `tests/Unit/Service/EndpointCacheServiceTest.php::testABrokenCacheFallsBackToOpenRegister` (phpunit); backend behaviour with no browser surface

#### Scenario: clearCache drops both cache layers

- **GIVEN** endpoints are modified
- **WHEN** `clearCache` is called
- **THEN** the in-memory and distributed caches are dropped so the next
  resolution reloads fresh data.

**Notes:**
- `createEndpointRegex` duplicates `EndpointMapper::createEndpointRegex` by
  design (the docblock notes this is "to maintain cache service independence").
  Documented as observed duplication.
- @e2e exclude covered by `tests/Unit/Service/EndpointCacheServiceTest.php::testClearingEmptiesBothCachesAndTheStatsSaySo` (phpunit); backend behaviour with no browser surface

### Requirement: Request and Response Normalisation (REQ-EP-005)

The system MUST normalise inbound and outbound payloads. Inbound: parse raw
`php://input` (`getRawContent`), decode JSON, XML (when the content-type or a
content sniff via `looksLikeXml` indicates XML), or multipart form data
(`parseContent`); normalise request headers including optional proxy headers
(`getHeaders`). Outbound: map upstream validation errors into an RFC-7807-shaped
problem response (`transformError` + `parseMessage`); rewrite internal
OpenRegister UUID references to public endpoint URLs on output
(`replaceInternalReferences` / `replaceUuidsInArray`) and rewrite incoming URLs
back to internal UUIDs on input (`rewriteExternalReferences`); normalise the
OpenRegister `extend` syntax (`reduceExtendKeys`).

@e2e exclude backend normalisation internals — covered by Newman/PHPUnit, not browser UI

#### Scenario: request body is decoded by content type

- **GIVEN** a request body of JSON, XML, or multipart form data
- **WHEN** `parseContent` runs
- **THEN** the body is decoded to the corresponding structured array (falling
  back to request params when decoding fails).

#### Scenario: validation error becomes an RFC-7807 problem document

- **GIVEN** an upstream "Validation failed" error with a missing-property
  message
- **WHEN** `transformError` / `parseMessage` run
- **THEN** the response is a problem document with `type`, `code`, `status`,
  `instance`, `detail`, and an `invalidParams` array.

#### Scenario: internal UUIDs are rewritten to public URLs on output

- **GIVEN** a serialised object containing internal UUID references
- **WHEN** `replaceInternalReferences` runs
- **THEN** the UUIDs are replaced with public endpoint URLs in the output.
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceReplaceUuidsTest.php::testMappedValuesBecomeUrlsAndIdentityFieldsStay` (phpunit); backend behaviour with no browser surface

#### Scenario: public URLs are rewritten to internal UUIDs on input

- **GIVEN** an inbound payload containing public object URLs
- **WHEN** `rewriteExternalReferences` runs
- **THEN** the URLs are rewritten to internal OpenRegister UUIDs before
  persistence.
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceRewriteReferencesTest.php::testAPublicUrlOfThisInstanceIsPairedWithItsInternalId` (phpunit); backend behaviour with no browser surface. The rewrite pairs the url with the id its endpoint path ends in, and leaves urls of other hosts, plain values, lists and urls without an endpoint alone

#### Scenario: extend parameter is normalised

- **GIVEN** a request with an `extend` parameter
- **WHEN** `reduceExtendKeys` runs
- **THEN** the extend syntax is normalised for the OpenRegister mapper.

**Notes:**
- `getHeaders` filters `HTTP_`-prefixed server keys and conditionally excludes
  `X-Forwarded*` / `X-Real-IP` / `X-Original-Uri` proxy headers unless
  proxy-header mode is requested.
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceMessageAndExtendHelpersTest.php::testExtendKeysBecomeANestedTree` (phpunit); backend behaviour with no browser surface

### Requirement: Absolute self-URL and HAL `_links` rendering helper (REQ-EP-006)

The endpoint runtime MUST provide a generic output helper that renders an
absolute `url` self-link and HAL `_links` on emitted resources, derived from
`IURLGenerator` and the resolved endpoint path so the value is correct across
hosts and environments. The helper MUST be selectable per Endpoint (via an
after-Rule / output flag) and MUST NOT require the value to be hard-coded in a
Mapping.

@e2e exclude backend output rendering — covered by PHPUnit/Newman, no browser UI

#### Scenario: Emitted resource carries an absolute self-URL
- GIVEN an Endpoint with the self-URL/HAL output helper enabled
- WHEN a resource is emitted from the dispatch pipeline
- THEN the resource carries an absolute `url` self-link built from the request host and the resolved endpoint path
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTest.php::testRenderSelfUrlAndHalStampsAbsoluteSelfLink` (phpunit); backend behaviour with no browser surface

#### Scenario: HAL `_links` reflect the resource and its relations
- GIVEN a resource with related sub-resources
- WHEN the self-URL/HAL helper renders it
- THEN a `_links.self.href` and relation links are present as absolute URLs

#### Scenario: Self-URL is stable across environments
- GIVEN the same object served from two environments with different hosts
- WHEN each renders the resource
- THEN each `url` reflects its own host (no hard-coded host leaks from a Mapping)

**Implementation:** `EndpointService::renderSelfUrlAndHal()` (generic public
helper) + a `selfurl_hal` rule type dispatched from `EndpointService::processRules()`.
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTest.php::testRenderSelfUrlAndHalReflectsItsOwnHost` (phpunit); backend behaviour with no browser surface

### Requirement: PUT-all-mandatory vs PATCH-partial enforcement (REQ-EP-007)

The endpoint runtime MUST enforce, per the VNG/REST contract, that a PUT request
supplies all mandatory fields of the target schema (rejecting the request when a
mandatory field is absent) while a PATCH request applies a partial update
(leaving unspecified fields unchanged). The behaviour MUST be selectable per
Endpoint so non-VNG endpoints are unaffected.

@e2e exclude backend dispatch semantics — covered by PHPUnit/Newman, no browser UI

#### Scenario: PUT without a mandatory field is rejected
- GIVEN an Endpoint with PUT/PATCH semantics enabled and a PUT body missing a mandatory field
- WHEN the request is dispatched
- THEN the request is rejected with a validation error and the object is not modified

#### Scenario: PATCH updates only the supplied fields
- GIVEN an existing object and a PATCH body supplying a subset of fields
- WHEN the request is dispatched
- THEN only the supplied fields are updated and all other fields retain their prior values

#### Scenario: Semantics are opt-in per endpoint
- GIVEN an endpoint without PUT/PATCH semantics enabled
- WHEN a PUT request omits a mandatory field
- THEN the existing (pre-change) dispatch behaviour applies unchanged

**Implementation:** `EndpointService::checkPutMandatoryFields()`, gated by the
Endpoint's `putPatchSemantics` boolean (default `false`), enforced in the PUT
branch of `handleSchemaRequest()`.

### Requirement: Deprecated-product-version dispatch attaches Sunset/Deprecation headers (REQ-EP-008)

The system MUST, via `EndpointService::handleRequest()`'s existing
header-merge choke point (the same one that attaches the
`RateLimit-*`/`Retry-After` headers per `consumer-management`
`REQ-CON-RL-003`), when the dispatched endpoint belongs to an `api_product`
whose `status` is `deprecated`, merge a `Deprecation: true` header and a
`Sunset` header (RFC 8594, HTTP-date format derived from the product's
`sunsetDate`) into the response, for every method and every dispatch path
(simple fast-path `REQ-EP-002` and full pipeline `REQ-EP-003` alike). This
is the runtime mechanism backing `api-product-gateway` `REQ-APG-006`; this
requirement documents where in the dispatch pipeline it is wired, not the
product-level contract itself.

@e2e exclude backend header attachment — covered by Newman, no browser UI

#### Scenario: the fast path also carries deprecation headers

- GIVEN a "simple" endpoint (`REQ-EP-002`) that belongs to a `deprecated` `api_product`
- WHEN a GET request is served via the fast path
- THEN the response carries `Deprecation: true` and `Sunset` despite bypassing the full rule pipeline

#### Scenario: the full pipeline path also carries deprecation headers

- GIVEN a non-simple endpoint (`REQ-EP-003`) that belongs to a `deprecated` `api_product`
- WHEN a request runs the full before/dispatch/after pipeline
- THEN the response carries `Deprecation: true` and `Sunset` alongside any rule-produced headers

#### Scenario: an endpoint in no product carries neither header

- GIVEN an endpoint that belongs to no `api_product`
- WHEN a request is dispatched
- THEN the response carries neither `Deprecation` nor `Sunset` — no change from pre-change behaviour

### Requirement: Inbound observability logging for API-product-scoped endpoints (REQ-EP-009)

The system MUST, for a request dispatched through an `Endpoint` that
belongs to at least one `api_product`, persist a `direction: inbound`
`call_log` row on completion (success or error) carrying the resolved
`product` uuid,
the dispatched `endpoint` uuid, the final `statusCode`, and a `responseTime`
in milliseconds measured from dispatch start to response ready — extending
the existing 429-only inbound logging (`consumer-management`
`REQ-CON-RL-004`) to every outcome, but scoped to product-attached endpoints
only (an endpoint in no `api_product` continues to log inbound rows only on
429, exactly as today). The write MUST be best-effort: a logging failure
MUST NOT block or alter the response (same pattern as
`recordInboundThrottle()`).

@e2e exclude backend inbound logging — covered by PHPUnit, no browser UI

#### Scenario: a successful product-scoped request is logged with duration

- GIVEN an endpoint that belongs to an `api_product`
- WHEN a request to it completes with HTTP 200 in 42ms
- THEN a `call_log` row is persisted with `direction: inbound`, `statusCode: 200`, `product: <uuid>`, `endpoint: <uuid>`, and `responseTime: 42`
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testRecordInboundCallLogPersistsRowWithProductAndEndpoint` (phpunit); a 200 in 42.4ms is saved as an inbound row with the product and endpoint uuids and responseTime 42; backend behaviour with no browser surface

#### Scenario: an errored product-scoped request is logged too

- GIVEN an endpoint that belongs to an `api_product`
- WHEN a request to it fails with HTTP 500
- THEN a `call_log` row is persisted with `direction: inbound`, `statusCode: 500`, and the product/endpoint linkage, so it counts toward that product's error rate
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testRecordInboundCallLogRecordsAnErroredRequest` (phpunit); a 500 is saved as an inbound row with the product and endpoint linkage; backend behaviour with no browser surface

#### Scenario: a non-product endpoint's successful requests are still not logged

- GIVEN an endpoint that belongs to no `api_product`
- WHEN a request to it completes with HTTP 200
- THEN no `call_log` row is persisted for it (unchanged from pre-change behaviour; only its 429s would be, per `REQ-CON-RL-004`)
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceHandleRequestGoldenTest.php::testANonProductEndpointsSuccessfulRequestIsNotLogged` (phpunit); a 200 on an endpoint no product lists saves no call_log row, and the same 200 on a listed endpoint saves one; backend behaviour with no browser surface

#### Scenario: a logging failure never blocks the response

- GIVEN the `call_log` write raises an exception (e.g. OpenRegister temporarily unavailable)
- WHEN a product-scoped request otherwise succeeds
- THEN the response is still returned successfully and the logging failure is recorded only in the application log
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testRecordInboundCallLogFailureNeverThrows` (phpunit); a failing save does not throw out of recordInboundCallLog; backend behaviour with no browser surface

### Requirement: An endpoint's output mapping reshapes its answer (REQ-GTP-001)

When an endpoint has an `outputMapping`, integriq MUST apply that mapping to the answer body after the endpoint's `after` rules have run. A list answer MUST have each item mapped and MUST keep its pagination fields.

#### Scenario: a consumer gets the partner's shape, not the register's
- GIVEN an endpoint on the `zaak` schema with an output mapping that renames `identificatie` to `zaaknummer`
- WHEN a consumer calls the endpoint for one zaak
- THEN the answer carries `zaaknummer` and not `identificatie`
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceOutputMappingTest.php::testOneZaakIsAnsweredInThePartnersShape` (phpunit); backend behaviour with no browser surface

### Requirement: Path placeholders reach the upstream path (REQ-SCB-004)

An endpoint's address MAY name placeholders such as `{owner}`. Integriq MUST take their values from the incoming path. For an endpoint that proxies a source, it MUST put those values, and the query and body values, into the upstream path template before the call.

#### Scenario: a repository path is passed on
- GIVEN an endpoint `/labels/{owner}/{repo}` that proxies to `/hydra/label/{owner}/{repo}`
- WHEN a consumer calls `/labels/conduction/integriq`
- THEN the source receives a call on `/hydra/label/conduction/integriq`
- @e2e exclude covered by `tests/Unit/Service/EndpointUpstreamPathPassOnTest.php::testARepositoryPathIsPassedOn` (phpunit); backend behaviour with no browser surface

### Requirement: Endpoints answer without a Nextcloud session (REQ-SCB-005)

Every endpoint MUST be reachable without a Nextcloud login. An endpoint that needs a caller to identify itself MUST say so with an authentication rule in its rule pipeline. Without such a rule, anyone may call it.

#### Scenario: a public data endpoint answers an anonymous caller
- GIVEN an endpoint with no authentication rule
- WHEN a caller without a session or key calls it
- THEN the endpoint answers with its data
- @e2e exclude covered by `tests/Unit/Controller/EndpointsControllerSimplePathTest.php::testAPublicDataEndpointAnswersAnAnonymousCaller` (phpunit); the endpoint route is a PublicPage without CSRF, the controller takes no user session, and a rule-less endpoint answers 200 with its data

#### Scenario: an authentication rule closes it
- GIVEN the same endpoint with an authentication rule
- WHEN a caller without a key calls it
- THEN the answer is 403 forbidden (rule-pipeline: a missing key is 403, an invalid one 401) and the target is not called
- @e2e exclude covered by `tests/Unit/Service/EndpointAuthenticationClosesTest.php::testACallerWithoutAKeyIsRefusedBeforeTheTarget` (phpunit); the before-rules answer the apikey rule's 403 and dispatchAfterBeforeRules returns it without reading or writing any object for the register/schema target

### Requirement: A saved endpoint applies on the next request (REQ-SCB-006)

When an endpoint is created, changed or deleted, integriq MUST clear its endpoint cache. The next request MUST be resolved against the stored endpoints, without a restart.

#### Scenario: a changed address is used at once
- GIVEN an endpoint that has served requests on `/zaken`
- WHEN an administrator changes its address to `/cases` and saves
- THEN the next request to `/cases` reaches it, and `/zaken` answers 404
- @e2e exclude cache invalidation; covered by PHPUnit on the invalidation listener

### Requirement: An A2A agent's card points at the gateway (REQ-A2A-001)

Integriq MUST offer an endpoint `targetType` of `a2a` that proxies to a source holding an A2A agent. When a caller fetches the agent card through the endpoint, integriq MUST replace every address in it that points at the agent with the endpoint's public address. Every call to the agent through the endpoint MUST pass the endpoint's consumer authentication, rate limit and call logging.

#### Scenario: another agent reads the card and stays behind the gateway
- GIVEN an agent published through an `a2a` endpoint
- WHEN another agent fetches `/.well-known/agent-card.json` through the endpoint
- THEN the card's `url` is the endpoint's address, not the agent's own
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceA2aTargetTest.php::testTheCardFetchedThroughTheEndpointNamesTheGateway` (phpunit); backend behaviour with no browser surface

#### Scenario: a call without a key is refused
- GIVEN an `a2a` endpoint with an API key rule
- WHEN an agent calls it without a key
- THEN the call is refused with 401 and never reaches the agent
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceA2aTargetTest.php::testACallWithoutAKeyIsRefusedAndNeverReachesTheAgent` (phpunit); backend behaviour with no browser surface

### Requirement: An endpoint routes to one of several targets (REQ-UPRT-001)

Integriq MUST let an endpoint of type `api` carry a list of targets, each a source with a weight and an optional rule over the request's parameters, headers and JSON body. It MUST use the first group whose rule matches, else the targets without a rule, and MUST pick within the group by weight, or by a stable hash of the consumer when the endpoint is sticky. An endpoint without targets MUST behave as before.

#### Scenario: a new release gets five percent of the traffic
- GIVEN an endpoint with target `zaken-oud` at weight 95 and `zaken-nieuw` at weight 5
- WHEN consumers make a thousand calls
- THEN about fifty reach `zaken-nieuw`, and each call log names its target
- @e2e exclude covered by `tests/Unit/Service/Endpoint/UpstreamSelectorTest.php::testWeightsSplitTheTrafficWithinOnePercent` and `tests/Unit/Service/Endpoint/UpstreamRouterTest.php::testTheRoutingIsWrittenWithTheCallLogNeverOntoIt` (phpunit); backend behaviour with no browser surface

#### Scenario: archive requests go to the archive system
- GIVEN a target `zaken-archief` with a rule that matches `archief=true`
- WHEN a consumer calls with `?archief=true`
- THEN the call reaches `zaken-archief` and the call log gives the matched rule as the reason
- @e2e exclude covered by `tests/Unit/Service/Endpoint/UpstreamRouterTest.php::testARuleRoutesTheRequestAndIsTheReason` (phpunit); backend behaviour with no browser surface

### Requirement: A target that is down is skipped (REQ-UPRT-002)

Integriq MUST leave out a target whose source circuit breaker is open and cooling down. For GET, HEAD, PUT and DELETE it MUST retry once on another healthy target of the same group after a connection error or a 502, 503 or 504. It MUST NOT retry POST or PATCH. When no target is healthy it MUST answer 503 without calling any.

#### Scenario: one server fails and callers do not notice
- GIVEN two targets, one whose breaker has just opened
- WHEN a consumer sends a GET
- THEN the call goes to the healthy target and succeeds
- @e2e exclude covered by `tests/Unit/Service/Endpoint/UpstreamRouterTest.php::testAnIdempotentCallIsRetriedOnceOnAnotherTarget` (phpunit); backend behaviour with no browser surface

### Requirement: The call log records which target served a call (REQ-UPRT-003)

Integriq MUST record on each call log the target that served the call and the reason it was chosen. The endpoint page MUST show the split of calls per target.

#### Scenario: an administrator watches a canary
@e2e tests/e2e/endpoint-targets.spec.ts
- GIVEN an endpoint in a canary split
- WHEN the administrator opens its page after a day of traffic
- THEN they see how many calls each target served
- e2e: `tests/e2e/endpoint-targets.spec.ts`

### Requirement: An outside MCP server is published as a gateway endpoint (REQ-MCPX-001)

Integriq MUST offer an endpoint `targetType` of `mcp` that proxies MCP streamable HTTP to a source. It MUST apply the endpoint's consumer authentication, rate limit and quota before forwarding. It MUST keep the `Mcp-Session-Id` and `MCP-Protocol-Version` headers in both directions, MUST answer with the upstream's status and content type, and MUST relay a `text/event-stream` answer event by event up to a configured maximum duration.

#### Scenario: an assistant reaches a tool server only through the gateway
- GIVEN an endpoint `mcp/documents` of type `mcp` and a consumer with an API key
- WHEN the assistant sends `initialize` and then `tools/call` with the key
- THEN both reach the tool server with the same session id, and a call without a key gets 401
- @e2e exclude protocol proxying has no browser surface; covered by PHPUnit against a fixture MCP server

### Requirement: The call log names the MCP tool (REQ-MCPX-002)

For every call through an `mcp` endpoint integriq MUST record the JSON-RPC method and, for `tools/call`, the tool name in the call log, and the call log page MUST filter on them. Tool arguments MUST NOT be stored unless the endpoint enables it.

#### Scenario: an administrator finds every call to one tool
@e2e tests/e2e/mcp-call-log.spec.ts
- GIVEN calls to the tools `search` and `fetch` through one endpoint
- WHEN the administrator filters the call log by tool `search`
- THEN only the `search` calls are listed, each without its arguments
- e2e: `tests/e2e/mcp-call-log.spec.ts`

### Requirement: A tool can have its own rate limit (REQ-MCPX-003)

Integriq MUST let an administrator set a rate limit per tool on an `mcp` endpoint, counted per consumer. A call over the limit MUST get HTTP 429 with a JSON-RPC error that names the tool.

#### Scenario: an expensive tool is limited on its own
- GIVEN a limit of 10 calls a minute on tool `search`
- WHEN a consumer calls `search` an eleventh time within a minute
- THEN it gets 429 with a JSON-RPC error naming `search`, and a call to `fetch` still passes
- @e2e exclude covered by `tests/Unit/Service/Endpoint/McpProxyHandlerTest.php::testAToolOverItsOwnLimitIsRefused` (phpunit); backend behaviour with no browser surface

### Requirement: An endpoint can cache its answers (REQ-RCPE-001)

Integriq MUST let an administrator enable a response cache on an endpoint with a lifetime, the methods and status codes to cache, and the headers that vary the answer. The cache key MUST include the consumer unless the endpoint shares answers across consumers. Authentication and rate limits MUST run before a cache lookup. An upstream answer marked `private` or `no-store` MUST NOT be cached. An administrator MUST be able to clear one endpoint's cache.

#### Scenario: a busy lookup no longer reaches the source every time
- GIVEN an endpoint caching GET answers for 60 seconds
- WHEN the same consumer asks the same question twice within a minute
- THEN the source is called once, the second answer carries `X-Cache: HIT`, and the call log marks it as a hit
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceResponseCacheTest.php::testTheSameQuestionTwiceReachesTheSourceOnce` (phpunit); backend behaviour with no browser surface

#### Scenario: an administrator clears a stale answer
@e2e tests/e2e/endpoint-cache.spec.ts
- GIVEN a cached endpoint whose source data just changed
- WHEN the administrator presses clear cache on the endpoint page
- THEN the next call reaches the source
- e2e: `tests/e2e/endpoint-cache.spec.ts`

### Requirement: Every gateway error is a problem document (REQ-RCPE-002)

Integriq MUST answer every error from an endpoint with an RFC 9457 problem document and the content type `application/problem+json`, with `type` a URI, `title`, `status`, `detail` and `instance`. Validation errors MUST list each field in `invalid-params`. For one release the document MUST also carry the old `error` and `details` members.

#### Scenario: a client reads a failed authentication
- GIVEN a consumer with a wrong key
- WHEN it calls a protected endpoint
- THEN the answer is 401 with content type `application/problem+json`, a `type` URI for authentication failures, and the old `error` member still present
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceErrorHeadersTest.php::testTheErrorTransformKeepsTheChallenge` (phpunit); a 401 becomes a ProblemResponse with content type application/problem+json, type .../authentication-failed and error 'unauthorized'

### Requirement: Declarative id-fetch guard for single-object GET (REQ-EP-010)

When an Endpoint declares a fixed filter set (the set its `inputMapping`
injects for collection requests), the system MUST re-check the object that
`getObjects()`'s id-branch fetched against that set after `$mapper->find()`
resolves, and MUST return HTTP 404, not the object, when it does not match,
so a single-item GET enforces the same declarative gates as its collection
sibling. The guard is opt-in per Endpoint and generic, not ORI-specific.

#### Scenario: A fetched object matching the fixed filter set is returned normally

- **GIVEN** an Endpoint whose fixed filter set is `{lifecycle: "published"}`
- **AND** the object at the requested id has `lifecycle: "published"`
- **WHEN** `getObjects()`'s id-branch resolves the object
- **THEN** the object is returned as today, unchanged
- @e2e exclude covered by `tests/Unit/Service/EndpointIdFetchGuardTest.php::testAnObjectMatchingTheFixedFiltersPasses` (phpunit); EndpointIdFetchGuard admits an object with lifecycle published on an endpoint fixed to lifecycle published, so the id branch returns it as before

#### Scenario: A fetched object failing the fixed filter set 404s instead of returning

- **GIVEN** an Endpoint whose fixed filter set is `{lifecycle: "published"}`
- **AND** the object at the requested id has `lifecycle: "draft"`
- **WHEN** `getObjects()`'s id-branch resolves the object
- **THEN** the response is HTTP 404, not the draft object
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTest.php::testADraftAnswersTheSameNotFoundAsAMissingObject` (phpunit); backend behaviour with no browser surface

#### Scenario: An Endpoint with no declared fixed filter set is unaffected

- **GIVEN** an Endpoint with no fixed filter set configured (today's default
  for every existing Endpoint)
- **WHEN** `getObjects()`'s id-branch resolves an object
- **THEN** behaviour is unchanged from pre-change — the object is returned
- @e2e exclude covered by `tests/Unit/Service/EndpointIdFetchGuardTest.php::testNoFixedFiltersAdmitsEverything` (phpunit); with no fixed filters EndpointIdFetchGuard admits even a draft, so an existing endpoint returns any object that exists
  as long as it exists, exactly as today

#### Scenario: The guard checks the object's own field, not a request parameter

- **GIVEN** an Endpoint whose fixed filter set includes a discriminator field
  (e.g. `decisionType: "motion"`)
- **WHEN** the fetched object's own `decisionType` field is `"amendment"`
- **THEN** the response is HTTP 404, regardless of what (if anything) the
  caller supplied in the request
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTest.php::testTheGuardIgnoresTheCallersOwnDiscriminator` (phpunit); backend behaviour with no browser surface

### Requirement: An endpoint may name its target register and schema by slug (REQ-EP-011)

An Endpoint's `targetId` MAY name its register and schema by slug
(`decidiq/meeting`) as well as by id (`20/111`). The system MUST resolve the
register by id or slug, and the schema by id or slug AMONG THE REGISTER'S OWN
SCHEMAS, because a schema slug such as `person` exists in more than one
register. A target that names no register, or a schema the register does not
hold, MUST NOT resolve to any other register's schema.

#### Scenario: A target named by slug reaches the register's own schema

- **GIVEN** decidiq's register holds a schema with slug `meeting`
- **AND** an Endpoint with `targetId: "decidiq/meeting"`
- **WHEN** a request reaches the endpoint
- **THEN** it reads decidiq's `meeting` schema
- @e2e exclude covered by `tests/Unit/Service/EndpointTargetResolverTest.php::testATargetNamedBySlugReachesTheRegistersOwnSchema` (phpunit); backend behaviour with no browser surface

#### Scenario: A schema outside the register does not resolve

- **GIVEN** an Endpoint with `targetId: "decidiq/vote"` and decidiq's register holds no `vote` schema
- **WHEN** the target is resolved
- **THEN** it is not found, even when another register holds a `vote` schema
- @e2e exclude covered by `tests/Unit/Service/EndpointTargetResolverTest.php::testASchemaOutsideTheRegisterDoesNotResolve` (phpunit); backend behaviour with no browser surface

#### Scenario: A target of two ids is unchanged

- **GIVEN** an Endpoint with `targetId: "20/111"`
- **WHEN** the target is resolved
- **THEN** it is register 20 and schema 111, used as it is, with no lookup
- @e2e exclude covered by `tests/Unit/Service/EndpointTargetResolverTest.php::testATargetOfTwoIdsIsUsedWithoutALookup` (phpunit); backend behaviour with no browser surface

### Requirement: An endpoint's fixed filters narrow its collection, and no path skips them (REQ-EP-012)

An Endpoint's `fixedFilters` (REQ-EP-010) MUST also narrow its collection
GET: each fixed filter is added to the query and wins over any value the
caller sent for the same field. An Endpoint that declares `fixedFilters` MUST
NOT be served by the fast path for simple public endpoints, which answers a
single object without the id-fetch guard.

#### Scenario: The collection is narrowed over the caller's own filter

- **GIVEN** an Endpoint whose `fixedFilters` are `{lifecycle: "published"}`
- **WHEN** a caller requests the collection with `lifecycle=draft`
- **THEN** the query asks for `lifecycle` `published`, so one declaration gates the list and the single objects in it and the two cannot drift apart
- @e2e exclude covered by `tests/Unit/Service/OriPublicEndpointsTest.php::testTheEventsListReachesDecidiqsMeetingsAndOnlyPublishedOnes` (phpunit); a caller asking the events collection for lifecycle draft gets a query for lifecycle published: the endpoint's fixed filter wins over the caller's

#### Scenario: A public endpoint with fixed filters is not served by the fast path

- **GIVEN** an Endpoint with `isPublic: true`, no rules and `fixedFilters` `{decisionType: "motion"}`
- **WHEN** a GET reaches it
- **THEN** it is handled by the full endpoint pipeline, where the id-fetch guard runs
- @e2e exclude covered by `tests/Unit/Controller/EndpointsControllerTest.php::testAnEndpointWithFixedFiltersNeverTakesTheFastPath` (phpunit); backend behaviour with no browser surface

### Requirement: A public endpoint may declare its own anonymous rate limit (REQ-EP-013)

An Endpoint MAY declare `anonymousRateLimit` (`{requestsPerWindow,
windowSeconds}`). When a request resolves no consumer (the endpoint has no
authentication rule, or the rule authenticates no consumer), the system MUST
count the request per endpoint and per client address, and MUST answer HTTP
429 once the count passes `requestsPerWindow` within the window. An Endpoint
that declares it MUST NOT be served by the fast path for simple public
endpoints, which runs no rate limit.

#### Scenario: The 121st anonymous request in a minute is refused

- **GIVEN** an Endpoint with `anonymousRateLimit` `{requestsPerWindow: 120, windowSeconds: 60}`
- **WHEN** one client address sends 121 requests within the minute
- **THEN** the first 120 are served and the 121st answers HTTP 429
- **AND** another client address, or another endpoint, is counted separately
- **AND** an identified consumer is held to its own consumer or tier limit (REQ-CON-RL-002) instead
- @e2e exclude covered by `tests/Unit/Service/OriPublicEndpointsTest.php::testThe121stAnonymousRequestInAMinuteIsRefused` (phpunit); 120 calls from one address pass, the 121st answers 429, another address and another endpoint keep their own count, and an identified consumer from the spent address is held to its own limit; backend behaviour with no browser surface

#### Scenario: An endpoint without the setting is not throttled

- **GIVEN** an Endpoint without `anonymousRateLimit`
- **WHEN** an unidentified caller sends a request
- **THEN** the endpoint applies no rate limit of its own: an Endpoint without `anonymousRateLimit` is unchanged
- @e2e exclude covered by `tests/Unit/Service/OriPublicEndpointsTest.php::testAnEndpointWithoutAnAnonymousLimitIsNotThrottled` (phpunit); backend behaviour with no browser surface

### Requirement: An endpoint may declare its own CORS policy (REQ-EP-014)

An Endpoint MAY declare `cors` (`{allowedOrigin, allowedMethods,
allowedHeaders}`). `allowedOrigin` is `self` (the instance's own origin:
scheme, host and port of `overwrite.cli.url`, or `*` when that is not set),
`*`, or one origin. When an Endpoint declares it, the preflight (`OPTIONS`)
for a path that resolves to it and every answer it serves MUST carry that
origin, those methods and those headers (each with the default its scenario
shows), and MUST NOT allow credentials.

#### Scenario: The ORI endpoints answer decidiq's CORS values

- **GIVEN** an ORI Endpoint with `cors` `{allowedOrigin: self, allowedMethods: [GET, OPTIONS]}`
- **AND** `overwrite.cli.url` is `https://raad.example.nl/index.php`
- **WHEN** a browser on another origin sends the preflight for that endpoint's path
- **THEN** the answer allows origin `https://raad.example.nl`, methods `GET, OPTIONS` and headers `Authorization, Content-Type, X-Requested-With`
- **AND** `Access-Control-Allow-Credentials` is `false`
- **AND** the headers are the default `Authorization, Content-Type, X-Requested-With` because the policy names none; methods left out default to `GET, OPTIONS`
- **AND** the GET it then sends carries the same headers
- @e2e exclude HTTP header contract, covered by PHPUnit (EndpointsControllerTest, EndpointCorsPolicyTest) and TC-13 in the parity run, not browser UI

#### Scenario: An endpoint without the setting keeps the default preflight

- **GIVEN** an Endpoint without `cors`, or a path no single endpoint matches
- **WHEN** a browser sends the preflight for that path
- **THEN** the existing preflight answers: the caller's origin is echoed and credentials are not allowed, as before
- @e2e exclude HTTP header contract, covered by PHPUnit (EndpointsControllerTest, EndpointCorsPolicyTest) and TC-13 in the parity run, not browser UI

#### Scenario: A malformed policy is refused

- **GIVEN** a `cors` policy that names a credentials setting, or lists its methods as one string
- **WHEN** the Endpoint is saved
- **THEN** the schema refuses the policy
- @e2e exclude HTTP header contract, covered by PHPUnit (EndpointsControllerTest, EndpointCorsPolicyTest) and TC-13 in the parity run, not browser UI

### Requirement: An endpoint can be switched off without being deleted (REQ-EP-015)

An Endpoint MAY declare `enabled`. Left out, it is `true`. An endpoint with
`enabled: false` SHALL answer exactly as a path no endpoint is registered for
(404), so a switched-off public endpoint discloses nothing about what it would
serve. The ORI parity endpoints whose visibility decidiq decides by rule rather
than by a filter are seeded switched off: `persons` and `memberships` (a person
is public only through a public-role membership, `OriPersonPublicationRule`;
FINISH-ORDER DECISIONS, 25 Nov 2026 late) and `votes` and `voteevents` (public
only when the round is closed and its decision is public,
`OriVotePublicationRule`). No fixed filter can express these yet. An upgrade
switches off the ones already seeded, once; an administrator who switches one
back on afterwards is not overruled.

#### Scenario: A switched-off endpoint answers like an unknown path

- **GIVEN** the Endpoint `ori-parity/v1/persons/{{id}}` with `enabled: false`
- **WHEN** an anonymous caller requests `/api/endpoint/ori-parity/v1/persons`
- **THEN** the answer is the same 404 as for a path no endpoint is registered for
- @e2e exclude covered by `tests/Unit/Controller/EndpointsControllerTest.php::testASwitchedOffEndpointAnswersLikeAnUnknownPath` (phpunit); backend behaviour with no browser surface

#### Scenario: An endpoint without the setting is served

- **GIVEN** an Endpoint that does not declare `enabled`
- **WHEN** its path is requested
- **THEN** it is served as before
- @e2e exclude covered by `tests/Unit/Controller/EndpointsControllerTest.php::testAnEndpointWithoutTheSettingIsServed` (phpunit); backend behaviour with no browser surface

#### Scenario: The upgrade switches off the seeded ruled endpoints once

- **GIVEN** an install that seeded `ori-parity-persons`, `ori-parity-memberships`, `ori-parity-votes` and `ori-parity-voteevents` before this change
- **WHEN** the app is upgraded
- **THEN** all four carry `enabled: false`
- **AND** a later upgrade leaves them as the administrator set them
- @e2e exclude repair step, covered by PHPUnit (DisableOriRuledEndpointsTest), not browser UI

### Requirement: A GraphQL API is proxied with operation-aware policies (REQ-GQLP-001)

Integriq MUST offer an endpoint `targetType` of `graphql` that forwards GraphQL over HTTP to a source. It MUST parse the request to find the operation type and name, MUST refuse an operation outside a configured allowlist or deeper than a configured depth before calling the source, MUST apply per-operation rate limits per consumer, and MUST record the operation in the call log.

#### Scenario: an unlisted operation never reaches the source
- GIVEN a `graphql` endpoint that allows only `zaakDetails` and `zakenLijst`
- WHEN a consumer sends a mutation named `verwijderZaak`
- THEN the answer is 403 with a GraphQL error, and the source receives nothing
- @e2e exclude covered by `tests/Unit/Service/Endpoint/GraphqlProxyHandlerTest.php::testAnUnlistedOperationIsRefused` (phpunit); backend behaviour with no browser surface

#### Scenario: an administrator finds the slow operation
@e2e tests/e2e/graphql-call-log.spec.ts
- GIVEN calls of two operations through one endpoint
- WHEN the administrator filters the call log by operation `zakenLijst`
- THEN only those calls are listed with their durations
- e2e: `tests/e2e/graphql-call-log.spec.ts`

### Requirement: A web server or broker asks integriq who may connect (REQ-GQLP-002)

Integriq MUST serve a connection authorization route that a web server or MQTT broker calls before it opens a WebSocket, gRPC or MQTT connection. The route MUST accept only calls carrying the configured server secret, MUST resolve the client's credential to a consumer, MUST check the scopes of the matching stream endpoint and a connection rate limit, MUST log the connection, and MUST answer 200 with the consumer id or refuse with 401 or 429.

#### Scenario: a WebSocket client without a key is refused
- GIVEN nginx configured with the documented `auth_request` to integriq and a stream endpoint `ws/meldingen`
- WHEN one client connects with a valid key and another without
- THEN only the first connection opens, and the call log shows one allowed and one refused connection
- @e2e exclude needs a real web server; walked once against nginx in the dev compose

#### Scenario: an MQTT subscription is checked by its filter
- GIVEN an MQTT stream endpoint on `meldingen/#` and Mosquitto asking integriq through mosquitto-go-auth
- WHEN a client subscribes to `meldingen/#` and another to `elders/#`
- THEN the first subscription is admitted, because every topic its filter names is covered by the endpoint's filter, and the second is refused
- @e2e exclude needs a real MQTT broker; walked once against Mosquitto in the dev compose

### Requirement: WebSocket, gRPC and MQTT traffic reaches the upstream through a documented server (REQ-GQLP-003)

Integriq MUST ship a tested web server configuration for WebSocket and gRPC and a tested broker configuration for MQTT. Each configuration MUST carry the traffic between the client and the upstream service, and MUST ask integriq's connection authorization route before it opens a connection. Integriq MUST NOT hold the long-lived connection itself.

#### Scenario: a gRPC call passes to the upstream
- GIVEN the documented nginx configuration and a stream endpoint for a gRPC service
- WHEN a consumer with a valid key calls a method of that service
- THEN the call reaches the upstream service and the answer returns to the consumer
- AND the call log shows the allowed connection
- @e2e exclude needs a real web server; walked once against nginx in the dev compose

#### Scenario: an MQTT client publishes through the broker
- GIVEN the documented Mosquitto configuration and a stream endpoint for a topic
- WHEN a consumer with a valid key publishes on that topic
- THEN a subscriber on the upstream side receives the message
- AND a client without a key cannot connect to the broker
- @e2e exclude needs a real broker; walked once against Mosquitto in the dev compose

## Non-Functional Requirements

- **Performance:** the self-URL/HAL output helper adds negligible per-response overhead (URL construction only, no extra storage round-trip).
- **Internationalization:** PUT/PATCH validation errors are localisable (Dutch + English, hydra ADR-007) — not yet localised; see the archived change's tasks.md Deviations.
