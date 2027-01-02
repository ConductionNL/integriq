# dashboard-http-datasource Specification

## Purpose
TBD - created by archiving change dashboard-http-datasource. Update Purpose after archive.
## Requirements
### Requirement: dashboard-http-datasource capability is advertised for leaf probing

Integriq SHALL advertise a `dashboard-http-datasource` capability
(name, semantic version, enabled flag) through the app capability registry
so that a leaf app can detect its presence at runtime and degrade cleanly
when it is absent.

#### Scenario: Capability present
- GIVEN Integriq is installed with this change applied
- WHEN a leaf app queries the capability registry for `dashboard-http-datasource`
- THEN it SHALL receive the capability with an enabled flag set to true and a version string
- @e2e exclude covered by `tests/Unit/AppInfo/CapabilitiesTest.php::testAdvertisesTheDashboardHttpDatasource` (phpunit); a service behaviour of the dashboard datasource with no DOM surface

#### Scenario: Capability absent
- GIVEN Integriq is NOT installed
- WHEN a leaf app probes for the capability
- THEN the probe SHALL report absence and the leaf app SHALL NOT attempt any Integriq call
- @e2e exclude a service behaviour of the dashboard datasource, covered by `tests/Unit/Service/Datasource/DashboardDatasourceServiceTest.php` and `JsonPathLiteEvaluatorTest.php`, not by a DOM assertion

### Requirement: Resolve endpoint returns a single value from a named source

Integriq SHALL expose `POST /api/datasource/{sourceId}/resolve`
accepting `{ valueExpr, params?, ttl? }`, which runs the named `source`
through the existing HTTP-call engine and returns `{ value, fetchedAt,
stale }`.

#### Scenario: Successful resolve
- GIVEN a configured, enabled `source` the current user may read
- WHEN the user POSTs `{ "valueExpr": "$.data.open_count" }` to its resolve endpoint
- THEN Integriq SHALL fetch the source (applying its configured auth from the encrypted store), evaluate the JSONPath-lite expression against the response body, and return `{ value: <resolved>, fetchedAt: <iso8601>, stale: false }`
- @e2e exclude covered by `tests/Unit/Service/Datasource/DashboardDatasourceServiceTest.php::testSuccessfulResolveReturnsValue` (phpunit); a service behaviour of the dashboard datasource with no DOM surface

#### Scenario: Value expression finds nothing
- GIVEN a source whose response does not contain the expression's path
- WHEN the value is resolved
- THEN the response SHALL be `{ value: null, fetchedAt: <iso8601>, stale: false }` and SHALL NOT error
- @e2e exclude covered by `tests/Unit/Service/Datasource/DashboardDatasourceServiceTest.php::testMissingPathReturnsNullWithoutError` (phpunit); a service behaviour of the dashboard datasource with no DOM surface

#### Scenario: Read-only guarantee
- GIVEN any resolve request
- WHEN it is processed
- THEN Integriq SHALL only perform the source's read/GET operation and SHALL NOT mutate the source, its synchronizations, or any object
- @e2e exclude covered by `tests/Unit/Service/Datasource/DashboardDatasourceServiceTest.php::testResolveIsReadOnlyAndNeverMutatesTheSource` (phpunit); a service behaviour of the dashboard datasource with no DOM surface

### Requirement: Egress is constrained to the source, never the caller

Integriq SHALL derive the target host/URL exclusively from the stored
`source` configuration and SHALL NOT accept an arbitrary URL or host from
the caller.

#### Scenario: Caller cannot inject a URL
- GIVEN a resolve request whose body contains a `url` or `host` field
- WHEN it is processed
- THEN Integriq SHALL ignore any caller-supplied URL/host and use only the stored source location
- @e2e exclude covered by `tests/Unit/Service/Datasource/DashboardDatasourceServiceTest.php::testCallerSuppliedUrlIsIgnored` (phpunit); a service behaviour of the dashboard datasource with no DOM surface

#### Scenario: Credentials never returned
- GIVEN a source configured with an API key or bearer token in the encrypted store
- WHEN a value is resolved
- THEN the response SHALL contain only the resolved value and metadata, and SHALL NOT include the source URL, headers, or any credential
- @e2e exclude covered by `tests/Unit/Service/Datasource/DashboardDatasourceServiceTest.php::testResponseExcludesUrlHeadersAndCredentials` (phpunit); a service behaviour of the dashboard datasource with no DOM surface

### Requirement: Responses are cached with stale-on-error fallback

Integriq SHALL cache resolved values in `ICache` keyed by source id +
value expression + params, with TTL = min(requested ttl, source-configured
maximum), and SHALL serve a stale value when a refresh fails.

#### Scenario: Cache hit within TTL
- GIVEN a value resolved 60 seconds ago with ttl 300
- WHEN the same resolve request arrives again
- THEN Integriq SHALL return the cached value with `stale: false` and SHALL NOT perform a new upstream fetch
- @e2e exclude covered by `tests/Unit/Service/Datasource/DashboardDatasourceServiceTest.php::testCacheHitWithinTtlSkipsUpstreamFetch` (phpunit); a service behaviour of the dashboard datasource with no DOM surface

#### Scenario: Stale-on-error
- GIVEN a previously cached value whose upstream is now unreachable or returns non-2xx
- WHEN a refresh is attempted
- THEN Integriq SHALL return the last-known value with `stale: true`
- AND WHEN no cached value exists THEN it SHALL return `{ value: null, stale: true }`
- @e2e exclude covered by `tests/Unit/Service/Datasource/DashboardDatasourceServiceTest.php::testStaleOnErrorServesLastKnownValue` (phpunit); a service behaviour of the dashboard datasource with no DOM surface

#### Scenario: Per-source rate limit
- GIVEN a source configured with a per-source rate limit
- WHEN resolve calls exceed that rate within the window
- THEN excess calls SHALL be served from cache or rejected with a rate-limit response, and SHALL NOT hit the upstream
- @e2e exclude covered by `tests/Unit/Service/Datasource/DashboardDatasourceServiceTest.php::testRateLimitExceededServesStaleWithoutUpstreamCall` (phpunit); a service behaviour of the dashboard datasource with no DOM surface

### Requirement: Caller authorization honours the source's read access

Integriq SHALL require an authenticated Nextcloud user and SHALL honour
the source's own read-authorization.

#### Scenario: Unauthorized source
- GIVEN a source the current user may not read
- WHEN the user calls its resolve endpoint
- THEN Integriq SHALL return 403 and SHALL NOT perform the fetch
- @e2e exclude covered by `tests/Unit/Controller/DatasourceControllerTest.php::testUnauthorizedSourceReturns403` (phpunit); a service behaviour of the dashboard datasource with no DOM surface

#### Scenario: Unauthenticated caller
- GIVEN no authenticated Nextcloud session
- WHEN the resolve endpoint is called
- THEN Integriq SHALL reject the request per standard controller auth
- @e2e exclude a service behaviour of the dashboard datasource, covered by `tests/Unit/Service/Datasource/DashboardDatasourceServiceTest.php` and `JsonPathLiteEvaluatorTest.php`, not by a DOM assertion

