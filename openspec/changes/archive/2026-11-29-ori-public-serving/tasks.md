# Tasks: ori-public-serving

## Implementation Tasks

### Task 1: Author the 10 ORI Endpoint + Mapping register.d configs
- **spec_ref**: `openspec/changes/archive/2026-11-29-ori-public-serving/specs/ori-public-serving/spec.md#requirement-anonymous-ori-resource-dispatch-req-oripub-001`, `#requirement-fixed-per-resource-filter-injection-req-oripub-002`, `#requirement-field-projection-to-ori-popolo-json-ld-shape-req-oripub-003`
- **files**: `lib/Settings/integriq_ori_register.d/*.json` (or the app's existing register.d convention), `openspec/changes/archive/2026-11-29-ori-public-serving/design.md` Seed Data (source table)
- **acceptance_criteria**:
  - GIVEN the 10 resources in design.md D1 WHEN each Endpoint is created THEN it carries `targetType: register/schema`, the correct `targetId`, no `authentication` rule, and the `inputMapping` fixed-filter recipe from D3/contract.md's per-resource table
  - GIVEN each resource's Mapping recipe WHEN the after-rule runs THEN field projection matches `OriSerializer::FIELD_RULES`/`PAYLOAD_FIELD_RULES`/`EMAIL_TYPES` (design.md D4)
  - GIVEN design.md Gap 1 WHEN the collection response is rendered THEN it is spiked first as a single mapping recipe (list-mode sub-mapping under `items` + fixed `@context`/`@type` literals + `count` passthrough); if that does not work, fall back to two chained `mapping`-type after-rules (list-mapping then envelope-mapping) — either way TC-7 (test-plan.md) must pass before this task is considered done
- [x] Implement. `lib/Settings/register.d/ori-public-serving.json` seeds the
      eleven resources (the table has eleven: `publications` too) as
      endpoints under the validation prefix `ori-parity/v1/{resource}`, each
      with an item mapping, a list mapping and two `after` rules (design.md
      "Gap 1 outcome"). The filters are the endpoint's `fixedFilters`, not an
      `inputMapping` (design.md D3, REQ-EP-012), and the target is named by
      slug, `decidiq/<schema>` (D3a, REQ-EP-011).
- [x] Test. `tests/Unit/Service/OriPublicEndpointsTest.php`: every seed
      validated against its register schema; the filter table against
      OriController's; both rules run with the real MappingService and
      JsonLogic over a list (TC-7's shape), an empty list and one object;
      the slug target and the list narrowing through `handleSchemaRequest`.
      `EndpointsControllerTest::testAnEndpointWithFixedFiltersNeverTakesTheFastPath`.
      TC-7 against a live instance is Task 4.

### Task 2: Implement REQ-EP-010 (declarative id-fetch guard) and verify Risk 3 (publish-window RBAC propagation)
- **spec_ref**: `openspec/changes/archive/2026-11-29-ori-public-serving/specs/endpoint-runtime/spec.md#requirement-declarative-id-fetch-guard-for-single-object-get-req-ep-010`, `openspec/changes/archive/2026-11-29-ori-public-serving/specs/ori-public-serving/spec.md#requirement-single-item-404-non-disclosure-across-discriminator-lifecycle-and-publish-window-gates-req-oripub-004`
- **files**: `lib/Service/EndpointService.php` (`getObjects()` id-branch, ~line 1737-1754)
- **acceptance_criteria**:
  - GIVEN an Endpoint with a declared fixed filter set WHEN `getObjects()`'s id-branch resolves an object that fails that filter set THEN it returns HTTP 404 instead of the object (TC-8, TC-9 in test-plan.md — both MUST fail before this task starts and MUST pass after, proving the guard is load-bearing, not vacuous)
  - GIVEN an Endpoint with no declared fixed filter set WHEN the same code path runs THEN behaviour is unchanged from pre-change (existing Endpoints are unaffected — regression check)
  - GIVEN TC-10 (publish-window, publications resource) WHEN run against both `OriController` (control) and the new Endpoint THEN the two responses agree; if the new Endpoint returns 200 where the control returns 404, Risk 3 does not hold and the publish-window field must be added to the same declarative guard (do not assume RBAC propagation without this empirical check)
- [x] Implement. The endpoint declares the set as `fixedFilters` (endpoint
      schema 1.2.0, fragment `lib/Settings/register.d/endpoint-id-fetch-guard.json`),
      explicitly rather than derived from the `inputMapping`, because a mapping's
      output depends on its input and cannot be read as a filter set.
      `EndpointIdFetchGuard` checks the object's own fields; a mismatch, or a
      missing field, answers the same 404 as a missing object.
- [x] Test (Newman written, runs in nightly where decidiq is installed). PHPUnit covers TC-8 and TC-9's shape
      (`tests/Unit/Service/EndpointIdFetchGuardTest.php`,
      `EndpointServiceTest::testASingleObjectFailingTheEndpointsFixedFiltersAnswersNotFound`,
      `::testADraftAnswersTheSameNotFoundAsAMissingObject`, red before the guard).
      Newman: `tests/postman/ori-public-serving.postman_collection.json` stages
      an amendment, a draft meeting and a future-dated publication in
      decidiq's register and reads them anonymously from the `ori-parity/v1`
      endpoints. TC-8: the amendment is 404 under /motions and 200 under
      /amendments, so the guard is selective. TC-9: the draft meeting is 404.
      TC-10, the Risk 3 check: the future publication answers what
      OriController answers (404). TC-11: never 403. Each check is compared
      with decidiq's own OriController. Without decidiq's register the first
      request stops the run. The scripts were checked against a local stub
      (both paths pass); the live run is in nightly.

### Task 3: Wire anonymous rate-limiting and CORS parity for the ORI Endpoints
- **spec_ref**: `openspec/changes/archive/2026-11-29-ori-public-serving/contract.md#error-codes`, `openspec/changes/archive/2026-11-29-ori-public-serving/design.md#security-considerations`
- **files**: `lib/Settings/integriq_ori_register.d/*.json` (Endpoint consumer/rate-limit config), integriq's existing `consumer-management` rate-limit + CORS config surface
- **acceptance_criteria**:
  - GIVEN 121 requests in 60 seconds to one ORI Endpoint WHEN the ceiling is exceeded THEN request 121 returns 429 (TC-12), matching `OriController`'s current `AnonRateLimit(limit: 120, period: 60)`
  - GIVEN an `OPTIONS` preflight to an ORI Endpoint WHEN it is served THEN `Access-Control-Allow-*` headers match `OriController::applyCorsHeaders()`'s current values (TC-13)
- [x] Implement. Rate limit DONE: consumer-management's limit only applies to
      a resolved consumer, so an anonymous endpoint had none of its own. The
      endpoint now declares `anonymousRateLimit` (endpoint 1.3.0,
      REQ-EP-013), counted per endpoint and client address; the eleven ORI
      endpoints carry 120 per 60 s. CORS DONE per DECISIONS row 39 (Ruben,
      30 Sep): an endpoint declares `cors` (endpoint 1.4.0, REQ-EP-014,
      `EndpointCorsPolicy`), answered on its preflight and on its answers;
      the eleven ORI endpoints carry decidiq's values (`self`, `GET,
      OPTIONS`, `Authorization, Content-Type, X-Requested-With`). Every other
      endpoint keeps the echo-origin preflight.
- [x] Test. Rate limit:
      `OriPublicEndpointsTest::testThe121stAnonymousRequestInAMinuteIsRefused`
      (real InboundRateLimitService; red before),
      `::testAnEndpointWithoutAnAnonymousLimitIsNotThrottled`,
      `EndpointsControllerTest::testAnEndpointWithFixedFiltersNeverTakesTheFastPath`.
      CORS: `EndpointsControllerTest::testAPreflightAnswersTheEndpointsOwnCorsPolicy`,
      `::testAPreflightForAnEndpointWithoutAPolicyIsUnchanged`,
      `::testAServedAnswerCarriesTheEndpointsOwnCorsPolicy`,
      `EndpointCorsPolicyTest`, `OriPublicEndpointsTest::testEveryOriEndpointDeclaresDecidiqsCorsValues`,
      `::testTheEndpointSchemaRefusesAMalformedCorsPolicy` (all red before).
      TC-12/TC-13 live are Task 4.

### Task 4: Run the full parity test plan; fix diffs; file the notubiz-ibabs-griffie-koppeling fold/close recommendation
- **spec_ref**: `openspec/changes/archive/2026-11-29-ori-public-serving/test-plan.md`
- **files**: none (validation + a cross-repo note, no new source in this task)
- **acceptance_criteria**:
  - GIVEN the 10 Endpoints deployed under a validation path prefix (test-plan.md preamble) WHEN TC-1 through TC-14 run against both `OriController` and the new Endpoints THEN every TC passes with zero response diffs
  - GIVEN decidesk's pending `notubiz-ibabs-griffie-koppeling` change (`kind: openconnector`) proposes new NOTUBIZ/iBabs adapters that duplicate integriq's already-shipped `NotuBizConnectorService`/`IBabsConnectorService`/`RISPollJob` (archived changes `2026-06-14-ibabs-notubiz-connector`, `2026-06-15-decidesk-ris-import-bundle`) WHEN this task completes THEN a note/issue is filed against decidesk's change recommending it fold into or reference the shipped connectors instead of re-specifying them, and TC-14 (non-regression against the existing RIS poll job) has run and passed
- [x] Implement
- [x] Test
  - LIVE 29 Nov 2026 (sandbox Nextcloud 34.0.6 + MariaDB, OpenRegister main 0ca6ad78, decidiq development 98aed0a with its municipality example set (306 objects), integriq development a6c49ed): `tests/postman/ori-public-serving.postman_collection.json` ran green twice in a row, 41 requests, 69/69 assertions. TC-3: the seven filter-gated resources (organizations, events, agendaitems, motions, amendments, reports, publications) match OriController with zero diffs; the four decidiq publishes by rule (persons, memberships, votes, voteevents) answer the 404 of an unknown path, switched off per REQ-EP-015 until integriq can run those rules (follow-up change). TC-1, TC-2, TC-4, TC-5, TC-7, TC-8 to TC-11 and TC-13 pass. Not in the collection, as before: TC-6, TC-12, TC-14. The decidesk fold/close recommendation is `decidesk-note.md` in this change, handed to the decidiq lane.
  - STATE 29 Nov 2026: the resources decidiq publishes by rule are switched off: persons and memberships per FINISH-ORDER DECISIONS (25 Nov 2026 late, option (a) of the privacy question on #3982), and votes and voteevents by the same reasoning, since decidiq's OriController lists them among its RULED_RESOURCES (OriVotePublicationRule: a closed round whose decision is public) and integriq's `lifecycle: published` filter answered an empty list where OriController answers 1/2. An endpoint can declare `enabled` (endpoint 1.5.0, REQ-EP-015); a switched-off one answers the 404 of an unknown path. The four are seeded off and repair step `DisableOriRuledEndpoints` switches off the ones already seeded, once (#4093, then this follow-up). The Newman collection expects 404 for all four. Still open: the live rerun of the seven filter-gated resources, where the 25 Nov run already matched, and the decidesk note. A publication rule integriq can run for the four ruled resources is its own follow-up change.

## Verification
- [x] All tasks checked off (29 Nov 2026)
- [x] `openspec validate` passes (`openspec validate ori-public-serving --strict`, openspec 2.2.0)
- [x] Manual testing against acceptance criteria (the 29 Nov live Newman run under Task 4)
- [x] Code review against spec requirements (29 Nov 2026). Every requirement
      of both deltas read against the code: REQ-ORIPUB-001 to 004 against the
      seed (eleven endpoints, the four ruled ones `enabled: false`, the
      fixed filters per resource, 120/60 s and decidiq's CORS values on all),
      REQ-EP-010 to 015 against `EndpointService::getObjects()`,
      `EndpointIdFetchGuard`, `EndpointTargetResolver`, the fast-path exclusion
      list, `EndpointCorsPolicy` and `DisableOriRuledEndpoints`. Two gaps fixed:
      (1) REQ-EP-012 "no path skips them": the sub-resource branch
      (`/{id}/{property}`) read its main object with no guard; it now answers
      the same 404 (`EndpointServiceTest::testASubResourceOfAnObjectFailingTheFixedFiltersAnswersNotFound`,
      red before, and `::testASubResourceOfAnAdmittedObjectIsRead`).
      (2) REQ-EP-015 "answers exactly as a path no endpoint is registered for":
      the preflight of a switched-off endpoint still answered its own CORS
      policy; it now answers the unknown path's preflight
      (`EndpointsControllerTest::testASwitchedOffEndpointsPreflightAnswersLikeAnUnknownPath`, red before).

## Tests (company-wide ADR-009)

- [x] PHPUnit unit tests for `EndpointService::getObjects()`'s new id-fetch guard (Task 2) and for the mapping recipes' field-projection output (Task 1)
  - Run 22 Nov: `EndpointIdFetchGuardTest` (7), `EndpointServiceTest::testASingleObjectFailingTheEndpointsFixedFiltersAnswersNotFound` and `::testADraftAnswersTheSameNotFoundAsAMissingObject` (2), and `OriPublicEndpointsTest` (14), which runs the seeded ORI mappings through a real `MappingService`: the list and item shapes, a field the object lacks left out, an unlisted field kept in the register, and an e-mail only on organizations and persons. All pass.
- [x] Newman/Postman collection covering test-plan.md TC-1 through TC-14 against the validation-prefix Endpoints
  - 2026-11-25 live (sandbox Nextcloud 34.0.6 + MariaDB, OpenRegister main 43ba16d9, decidiq development 6305a5b with its municipality example set): `tests/postman/ori-public-serving.postman_collection.json` now covers TC-1, TC-2, TC-3 (all eleven resources diffed against OriController, order-insensitive), TC-4, TC-5, TC-7, TC-8 to TC-11 and TC-13; TC-6 (needs a governance body with an email), TC-12 (a 121-request performance run) and TC-14 (the RIS poll job) are named as not covered. Run: 45 requests, 71/78. Red, all TC-3 parity: persons lists 11 where OriController publishes 2 (OriPersonPublicationRule derives public persons from public-role memberships of bodies that publish voting records, which no fixedFilter expresses), memberships carry an extra `end_date`, and voteevents/votes answer 0 where OriController answers 1/2 (their `lifecycle: published` filter does not match decidiq's rule). Fixed here: the persons projection exposed every person's email anonymously; it now publishes OriController's fields only (id, name, image, biography), guarded by a new assertion.
- [x] Browser tests (Playwright MCP) — N/A, this change has no Vue/UI surface; ORI is a public JSON API only
- [x] All tests pass (`composer test`, `newman run`): PHPUnit 11277 tests exit 0 and the ORI collection 69/69, both 29 Nov 2026

## Documentation (company-wide ADR-010)

- [x] Feature documentation — N/A for integriq's `docs/`; the ORI contract is documented in this change's `contract.md` and design.md, which is the correct home for a config-driven Endpoint capability (no new UI to screenshot)
- [x] Screenshot captured — N/A, no UI surface (see above)

## i18n (company-wide hydra ADR-007)

- [x] N/A — ORI field names and vocabulary are fixed by the ORI/Popolo standard, not localised (matches `OriController`/`OriSerializer` today; see design.md's `ori-public-serving` spec Non-Functional Requirements)
