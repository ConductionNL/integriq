# Tasks: sources-route-distance-and-rdw-lookup

Kind: code. Size M. Halves for humaniq `expenses-travel-calculation` and `people-register-prefill` (rows humaniq `td-commute-allowance`, `exp-mileage`, `dm-plate-lookup`).

## Implementation tasks

### Task 1: The connection call command
- **spec_ref**: `openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-an-app-calls-a-connection-it-declared-through-a-typed-command-req-cc-001`
- **files**: `lib/Event/ConnectionCallRequestedEvent.php`, `lib/EventListener/ConnectionCallRequestedListener.php`, `lib/AppInfo/Application.php`
- **acceptance_criteria**:
  - GIVEN humaniq's `rdw-voertuigen` linked to `rdw-open-data` WHEN humaniq asks for plate `GB-123-X` THEN the result holds status 200 and the vehicle record
  - GIVEN a declared connection with no source WHEN it is called THEN the refusal is `not-linked` with the connection's title
  - GIVEN a path with `..` WHEN it is called THEN the refusal is `invalid` and no call is made
- [x] Implement
- [x] Test (PHPUnit with the real event class and a recorded RDW answer)

### Task 2: Route distance
- **spec_ref**: `openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-integriq-answers-the-road-distance-between-two-postcodes-req-cc-002`
- **files**: `lib/Event/RouteDistanceRequestedEvent.php`, `lib/EventListener/RouteDistanceRequestedListener.php`, `lib/EventListener/RouteDistanceService.php`
- **acceptance_criteria**:
  - GIVEN the PDOK mock and a recorded planner answer WHEN 2611 AB to 3011 AD by car is asked THEN the answer is 15.8 km with the provider named
  - GIVEN a postcode PDOK cannot place WHEN asked THEN the refusal is `unknown-postcode` naming it
- [x] Implement
- [ ] Test (PHPUnit; one live run with an OpenRouteService key on a dev instance)
  - Done: `tests/Unit/Service/RouteDistanceServiceTest.php` (11 tests: car commute on OpenRouteService answers 15.8 km with the provider named, e-bike on TomTom uses its bicycle mode, unknown and unplaceable postcodes refused as `unknown-postcode` naming them, an unanswered PDOK is not an unknown postcode, unsupported mode, non-planner source refused, unlinked planner `not-linked`, planner error `no-route`, postcodes normalised, other events ignored). Run 2026-11-30 on development 34e1f4d2e with `ConnectionCallServiceTest.php`: 21 tests, 68 assertions, OK.
  - Owed: the live run with an OpenRouteService key on a dev instance. External: needs an OpenRouteService API key, which the cloud sandbox does not hold; it stays open for a lane or a person that has one.

### Task 3: Templates and catalogue
- **spec_ref**: `openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-integriq-answers-the-road-distance-between-two-postcodes-req-cc-002`
- **files**: `lib/Settings/register.d/rdw-open-data-source.json`, `route-planner-openrouteservice-source.json`, `route-planner-tomtom-source.json`, `lib/Service/CatalogRegistryService.php`
- **acceptance_criteria**:
  - GIVEN an upgrade WHEN the catalogue is materialised THEN the three templates are listed in their categories
- [x] Implement
- [x] Test (PHPUnit on `CatalogRegistryService::collect()`)

### Task 4: Docs
- **spec_ref**: `openspec/changes/sources-route-distance-and-rdw-lookup/specs/connection-calls/spec.md#requirement-an-app-calls-a-connection-it-declared-through-a-typed-command-req-cc-001`
- **files**: `docs/features/`, `l10n/nl.json`, `l10n/en.json`
- **acceptance_criteria**:
  - GIVEN the docs WHEN an app developer reads them THEN both events, their fields and refusal codes are listed
- [x] Implement
- [x] Test (docs build)
  - `npm ci --legacy-peer-deps && npm run build` in `docs/` on 2026-11-21: the build succeeds, all 10 AI-baseline checks pass, and the build reports no warning for `docs/features/connection-calls.md`, which documents the route and RDW sources.

## Verification
- [x] `openspec validate sources-route-distance-and-rdw-lookup --strict` passes
  - OpenSpec 2.1.1, 2026-11-23: valid under `--strict`.
- [x] `composer check:strict` once before push; PHPUnit exit code read
  - 2026-11-30 on development 34e1f4d2e (all of this change's code merged): `COMPOSER_PROCESS_TIMEOUT=0 composer check:strict` exit 0, "ALL CHECKS PASSED" (no-legacy-types, routes, lint, phpcs, phpmd, psalm, phpstan, test:all). PHPUnit exit 0: 11524 tests, 56778 assertions, 8 skipped.
