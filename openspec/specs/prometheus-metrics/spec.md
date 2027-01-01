---
status: done
---

# Prometheus Metrics Endpoint

## Purpose

Expose application metrics in Prometheus text exposition format at `GET /api/metrics` for monitoring, alerting, and operational dashboards. Provide a health check endpoint at `GET /api/health` for liveness/readiness probes in container orchestration environments.

@e2e exclude metrics and health-check endpoints — no browser UI, verified by Newman/API tests
## Requirements

### Requirement: Metrics Endpoint (REQ-PROM-001)

The app MUST expose `GET /index.php/apps/integriq/api/metrics` returning `text/plain; version=0.0.4; charset=utf-8`. The endpoint MUST require admin authentication (Nextcloud admin session or API token). All metrics MUST follow the Prometheus text exposition format with `# HELP`, `# TYPE`, and metric lines.

#### Scenario: authenticated admin scrapes metrics

- **GIVEN** an authenticated Nextcloud admin user
- **WHEN** they request `GET /index.php/apps/integriq/api/metrics`
- **THEN** the response has status 200, content-type `text/plain; version=0.0.4; charset=utf-8`, and the body contains valid Prometheus exposition format lines.
- @e2e exclude covered by `tests/Unit/Controller/MetricsControllerTest.php::testMetricsDelegateToTheEngine` (phpunit) and, in ConductionNL/openregister, `tests/Unit/AppHost/Observability/MetricsAccessGuardTest.php::testAnAdminSessionIsServed`; integriq answers the engine's response unchanged, and the engine owns the exposition format and content type

#### Scenario: unauthenticated request is rejected

- **GIVEN** an unauthenticated user
- **WHEN** they request the metrics endpoint
- **THEN** the response is HTTP 401 Unauthorized and no metrics data is exposed.
- @e2e exclude covered by `tests/Unit/AppInfo/ApplicationMetricsAccessGuardTest.php::testTheDelegateGetsOpenRegistersOwnGuard` (phpunit) and, in ConductionNL/openregister, `tests/Unit/AppHost/Observability/MetricsAccessGuardTest.php::testAnAnonymousCallerIsUnauthorizedWhenNothingIsConfigured`; integriq's metrics route uses OpenRegister's guard, which refuses an anonymous caller

#### Scenario: scraper receives fresh metrics

- **GIVEN** a monitoring system (e.g., Prometheus scraper) with a valid API token
- **WHEN** it scrapes the metrics endpoint at its configured interval
- **THEN** fresh metrics are returned reflecting current application state, not cached values.
- @e2e exclude covered by, in ConductionNL/openregister, `tests/Unit/AppHost/Observability/MetricsAccessGuardTest.php::testTheConfiguredTokenServesAScraperWithoutASession`; integriq declares no `cacheTtl` on any metric, so each scrape reads current state

#### Scenario: partial failure returns degraded metrics

- **GIVEN** the metrics endpoint is called
- **AND** a database query for one metric category fails
- **WHEN** the remaining metric categories succeed
- **THEN** the failing metric emits a zero-value fallback and the endpoint still returns HTTP 200 with partial metrics (degraded but not broken).
- @e2e exclude covered by `tests/Unit/Observability/IntegriqMetricsProviderTest.php::testQueryFailureFallsBackToZeroValue` and `tests/Unit/Observability/IntegriqMetricsProviderEdgesTest.php::testAMissingServiceDegradesToPlaceholders` (phpunit): a failing query or an unresolvable service gives the zero fallback and every metric name is still emitted, so the provider never throws; `tests/Unit/Controller/MetricsControllerTest.php::testMetricsDelegateToTheEngine` answers the engine's response unchanged. Partly covered: the HTTP 200 itself is OpenRegister's metrics engine, which integriq delegates to

#### Scenario: frequent scrapes complete quickly

- **GIVEN** the metrics endpoint is called frequently (every 15 seconds)
- **WHEN** each scrape runs the database queries
- **THEN** query execution completes within 500ms using indexed COUNT queries on the existing Integriq tables.
- @e2e exclude a performance budget, not a functional behaviour; measured against a live instance, not asserted in a unit test

### Requirement: Application Info Gauge (REQ-PROM-002)

The app MUST expose an `integriq_info` gauge metric with labels `version` (app version), `php_version`, and `nextcloud_version`. The value is always 1. This enables Prometheus queries like `integriq_info{version="2.1.0"}` to track which version is deployed.

#### Scenario: info gauge carries version labels

- **GIVEN** Integriq version 2.1.0 is installed on Nextcloud 30.0.0 running PHP 8.3.0
- **WHEN** the metrics endpoint is called
- **THEN** the output includes `integriq_info{version="2.1.0",php_version="8.3.0",nextcloud_version="30.0.0"} 1`.
- @e2e exclude covered by, in ConductionNL/openregister, `tests/Unit/AppHost/Observability/MetricsEngineTest.php::testImplicitInfoAndUpAlwaysEmitted`; the engine prefixes the app id and builds the info gauge with these three labels for every app

#### Scenario: version label updates after upgrade

- **GIVEN** the app is upgraded from 2.1.0 to 2.2.0
- **WHEN** the metrics endpoint is called after upgrade
- **THEN** the version label reflects "2.2.0" on the next scrape.
- @e2e exclude same engine test; the version label is read from the installed app at each scrape, and integriq caches no metric

#### Scenario: unknown version defaults to 0.0.0

- **GIVEN** the app version cannot be determined
- **WHEN** the metrics endpoint is called
- **THEN** the version label defaults to "0.0.0" rather than omitting the metric.
- @e2e exclude same engine test; the info gauge is always emitted, with the version the engine's manifest loader resolves

### Requirement: Application Up Gauge (REQ-PROM-003)

The app MUST expose an `integriq_up` gauge metric. The value is 1 while the health status (REQ-PROM-010) is `ok`, and 0 when it is `degraded` or `error`, or when the health checks cannot run. OpenRegister's observability engine computes it; integriq opts in with `observability.health.upFollowsHealth: true` in `src/manifest.json`, without which the engine would report 1 whatever the checks say.

#### Scenario: healthy app reports up=1

- **GIVEN** the database check and the OpenRegister check pass
- **WHEN** the metrics endpoint is called
- **THEN** `integriq_up` is 1.
- @e2e exclude covered by `tests/vitest/observabilityManifest.spec.js::makes integriq_up follow the health status` (vitest) and, in ConductionNL/openregister, `tests/Unit/AppHost/MetricsEngineUpFollowsHealthTest.php::testOkHealthKeepsUpAtOne`

#### Scenario: lost database connection reports up=0

- **GIVEN** the database connection is lost
- **WHEN** the metrics endpoint is called
- **THEN** `integriq_up` is 0 (the endpoint itself may still respond if the framework can serve the request).
- @e2e exclude covered by `tests/vitest/observabilityManifest.spec.js::makes integriq_up follow the health status` (vitest) and, in ConductionNL/openregister, `tests/Unit/AppHost/MetricsEngineUpFollowsHealthTest.php::testDegradedOrFailedHealthMakesUpZero` and `::testThrowingHealthMakesUpZero`

#### Scenario: OpenRegister unavailable reports up=0

- **GIVEN** the database is reachable but OpenRegister's object service is not there
- **WHEN** the metrics endpoint is called
- **THEN** `integriq_up` is 0 and the health check names the failing `openregister` check.
- @e2e exclude covered by `tests/vitest/observabilityManifest.spec.js::checks the database as critical and OpenRegister as degraded` (vitest) and, in ConductionNL/openregister, `tests/Unit/AppHost/Observability/HealthCheckExecutorTest.php::testOrAvailableFailsWhenTheObjectServiceIsNotThere` and `tests/Unit/AppHost/MetricsEngineUpFollowsHealthTest.php::testDegradedOrFailedHealthMakesUpZero`

### Requirement: Sources Gauge by Type (REQ-PROM-004)

The app MUST expose `integriq_sources_total` as a gauge with label `type` (rest/soap/graphql/json/xml/ftp/sftp). The value is the current count of configured sources per type, queried from the `openconnector_sources` table grouped by `type` column.

#### Scenario: sources counted per type

@e2e exclude A metrics provider read by a scraper, not a browser journey. `IntegriqMetricsProviderCountsTest::testSourcesAreCountedPerType` (phpunit) counts five json, two soap and one xml source per type. The rendered scrape text is not parsed there.

- **GIVEN** there are 5 sources of type "json", 2 of type "soap", and 1 of type "xml"
- **WHEN** the metrics endpoint is called
- **THEN** the output includes `integriq_sources_total{type="json"} 5`, `integriq_sources_total{type="soap"} 2`, and `integriq_sources_total{type="xml"} 1`.
- @e2e exclude covered by `tests/Unit/Observability/IntegriqMetricsProviderCountsTest.php::testSourcesAreCountedPerType` (phpunit); json, soap and xml sources give 5, 2 and 1

#### Scenario: no sources emits a zero placeholder

@e2e exclude A metrics provider read by a scraper, not a browser journey. `IntegriqMetricsProviderCountsTest::testNoSourcesEmitsAZeroPlaceholder` (phpunit) keeps one zero series when no source exists.

- **GIVEN** no sources are configured
- **WHEN** the metrics endpoint is called
- **THEN** the output includes `integriq_sources_total{type="rest"} 0` as a zero-value placeholder.
- @e2e exclude covered by `tests/Unit/Observability/IntegriqMetricsProviderCountsTest.php::testNoSourcesEmitsAZeroPlaceholder` (phpunit); the placeholder is `type="rest"` at 0

#### Scenario: NULL type counted as rest

- **GIVEN** a source has a NULL type value in the database
- **WHEN** the metrics endpoint is called
- **THEN** it is counted under the default label "rest" (existing MetricsController behavior).

### Requirement: Call Counter by Status (REQ-PROM-005)

The app MUST expose `integriq_calls_total` as a counter with label `status` (HTTP status code). The value is the total number of API calls logged in the `openconnector_call_logs` table, grouped by `status_code`. This enables monitoring of error rates and API call volumes.

#### Scenario: calls counted per status code

@e2e exclude A metrics provider read by a scraper, not a browser journey. `IntegriqMetricsProviderCountsTest::testCallsAreCountedPerStatusCode` (phpunit) counts logged calls per status code.

- **GIVEN** 150 calls with status 200, 30 calls with status 400, and 5 calls with status 500 are logged
- **WHEN** the metrics endpoint is called
- **THEN** the output includes `integriq_calls_total{status="200"} 150`, `integriq_calls_total{status="400"} 30`, and `integriq_calls_total{status="500"} 5`.
- @e2e exclude covered by `tests/Unit/Observability/IntegriqMetricsProviderCountsTest.php::testCallsAreCountedPerStatusCode` (phpunit); counts per status code, with smaller numbers than the scenario

#### Scenario: no calls emits a zero placeholder

@e2e exclude A metrics provider read by a scraper, not a browser journey. `IntegriqMetricsProviderCountsTest::testNoCallsEmitsAZeroPlaceholder` (phpunit) keeps one zero series when no call was logged.

- **GIVEN** no calls have been logged
- **WHEN** the metrics endpoint is called
- **THEN** the output includes `integriq_calls_total{status="200"} 0` as a zero-value placeholder.
- @e2e exclude covered by `tests/Unit/Observability/IntegriqMetricsProviderCountsTest.php::testNoCallsEmitsAZeroPlaceholder` (phpunit); the placeholder is `status="200"` at 0

#### Scenario: new status appears on next scrape

- **GIVEN** a new call is logged with status 429 (rate limited)
- **WHEN** the next metrics scrape runs
- **THEN** `integriq_calls_total{status="429"}` appears with count 1.
- @e2e exclude covered by `tests/Unit/Observability/IntegriqMetricsProviderCountsTest.php::testCallsAreCountedPerStatusCode` (phpunit); a 429 call added to the log shows up as its own status with count 1 on the next collection

### Requirement: Synchronization Metrics (REQ-PROM-006)

The app MUST expose synchronization metrics: `integriq_synchronizations_total` (gauge, total configured synchronizations) and `integriq_synchronization_runs_total` (counter with label `status`, total sync log entries grouped by result). These enable monitoring of sync health and failure rates.

#### Scenario: synchronization counts and run results exposed

- **GIVEN** 10 synchronizations are configured **AND** 500 sync log entries exist (400 success, 80 partial, 20 error)
- **WHEN** the metrics endpoint is called
- **THEN** the output includes `integriq_synchronizations_total 10`, `integriq_synchronization_runs_total{status="success"} 400`, `integriq_synchronization_runs_total{status="partial"} 80`, and `integriq_synchronization_runs_total{status="error"} 20`.
- @e2e exclude covered in part by `tests/Unit/Observability/IntegriqMetricsProviderCountsTest.php::testSyncRunsAreCountedPerResult` (phpunit); the runs are counted per result; the total of configured synchronizations is not asserted

#### Scenario: no sync logs emit a zero placeholder

@e2e exclude A metrics provider read by a scraper, not a browser journey. `IntegriqMetricsProviderCountsTest::testNoSyncLogsEmitAZeroPlaceholder` (phpunit) keeps one zero series when no sync log exists.

- **GIVEN** no sync log entries exist
- **WHEN** the metrics endpoint is called
- **THEN** the output includes `integriq_synchronization_runs_total{status="success"} 0` as a zero-value placeholder.
- @e2e exclude covered by `tests/Unit/Observability/IntegriqMetricsProviderCountsTest.php::testNoSyncLogsEmitAZeroPlaceholder` (phpunit); the placeholder is `status="success"` at 0

#### Scenario: failed sync run increments error count

- **GIVEN** a sync run fails due to a source being disabled
- **WHEN** the sync log records the failure
- **THEN** the next scrape increments `integriq_synchronization_runs_total{status="error"}`.
- @e2e exclude covered by `tests/Unit/Observability/IntegriqMetricsProviderCountsTest.php::testSyncRunsAreCountedPerResult` (phpunit); one more error log entry raises the error count from 1 to 2

### Requirement: Endpoint Metrics (REQ-PROM-007)

The app MUST expose `integriq_endpoints_total` (gauge) counting the total number of registered endpoints, and `integriq_endpoint_hits_total` (counter with labels `endpoint`, `method`) tracking request counts per endpoint. This enables monitoring of which endpoints are most active.

#### Scenario: endpoint totals and per-endpoint hits exposed

- **GIVEN** 15 endpoints are registered **AND** endpoint "/api/objects" has received 200 GET and 50 POST requests
- **WHEN** the metrics endpoint is called
- **THEN** the output includes `integriq_endpoints_total 15`, `integriq_endpoint_hits_total{endpoint="/api/objects",method="GET"} 200`, and `integriq_endpoint_hits_total{endpoint="/api/objects",method="POST"} 50`.

#### Scenario: uncalled endpoint emits no hit metric

- **GIVEN** an endpoint is created but never called
- **WHEN** the metrics endpoint is called
- **THEN** it appears in `integriq_endpoints_total` but not in `integriq_endpoint_hits_total` (no zero-value emission per endpoint).

#### Scenario: hit metrics capped to top 100

- **GIVEN** the endpoint metrics query would return more than 100 distinct endpoint/method combinations
- **WHEN** the metrics endpoint is called
- **THEN** results are limited to the top 100 by hit count to prevent metric cardinality explosion.

### Requirement: Job Queue Metrics (REQ-PROM-008)

The app MUST expose `integriq_jobs_total` (gauge) counting configured jobs, and `integriq_job_runs_total` (counter with label `status`) counting job execution log entries. This enables monitoring of background job health.

#### Scenario: job counts and run results exposed

- **GIVEN** 5 jobs are configured **AND** job logs show 100 success runs and 10 error runs
- **WHEN** the metrics endpoint is called
- **THEN** the output includes `integriq_jobs_total 5`, `integriq_job_runs_total{status="success"} 100`, and `integriq_job_runs_total{status="error"} 10`.

#### Scenario: stuck job surfaced via health check

- **GIVEN** a job has been stuck (no recent runs) for over 1 hour
- **WHEN** the metrics endpoint is called
- **THEN** the job appears in `integriq_jobs_total` but its last run timestamp is available via the health check for alerting.

#### Scenario: no jobs emits zero total

- **GIVEN** no jobs are configured
- **WHEN** the metrics endpoint is called
- **THEN** `integriq_jobs_total 0` is emitted.

### Requirement: Mapping and Rule Metrics (REQ-PROM-009)

The app MUST expose `integriq_mappings_total` (gauge) and `integriq_rules_total` (gauge) counting configured mappings and rules respectively. These are lightweight counters providing operational overview.

#### Scenario: mapping and rule counts exposed

- **GIVEN** 20 mappings and 8 rules are configured
- **WHEN** the metrics endpoint is called
- **THEN** the output includes `integriq_mappings_total 20` and `integriq_rules_total 8`.

#### Scenario: deleted mapping lowers the count

- **GIVEN** a mapping is deleted
- **WHEN** the next metrics scrape runs
- **THEN** `integriq_mappings_total` reflects the decreased count.

#### Scenario: mapping count failure falls back to zero

- **GIVEN** database access fails for the mapping count
- **WHEN** the metrics endpoint collects this metric
- **THEN** a zero-value fallback is emitted with a warning logged.

### Requirement: Health Check Endpoint (REQ-PROM-010)

The app MUST expose `GET /index.php/apps/integriq/api/health` returning JSON with a `status` of `ok`, `degraded` or `error` and the result of each check. OpenRegister's observability engine serves it from the `observability.health` block of `src/manifest.json`, which declares two checks: `database` (critical) and `openregister`, OpenRegister's object service being available (degraded). The endpoint is a public page, so a readiness probe needs no credentials, and it never returns an exception message. Under the ADR-006 status policy a failed critical check answers HTTP 503; a failed degraded check answers 200 with status `degraded`.

#### Scenario: healthy app reports ok

- **GIVEN** the database is accessible and OpenRegister is available
- **WHEN** the health endpoint is called
- **THEN** the status is `ok` with both checks passing, and the answer is HTTP 200.
- @e2e exclude covered by `tests/Unit/Controller/HealthControllerOpenRegisterGuardTest.php::testHealthDelegatesWhenOpenRegisterEnabled` (phpunit), `tests/vitest/observabilityManifest.spec.js::checks the database as critical and OpenRegister as degraded` (vitest) and, in ConductionNL/openregister, `tests/Unit/AppHost/Observability/HealthCheckExecutorTest.php::testDatabaseCheckPasses` and `::testOrAvailableCheck`

#### Scenario: OpenRegister unavailable reports degraded

- **GIVEN** the database is accessible but OpenRegister's object service is not there
- **WHEN** the health endpoint is called
- **THEN** the status is `degraded` and the `openregister` check failed.
- @e2e exclude covered by, in ConductionNL/openregister, `tests/Unit/AppHost/Observability/HealthCheckExecutorTest.php::testOrAvailableFailsWhenTheObjectServiceIsNotThere`; integriq's own `tests/Unit/Controller/HealthControllerOpenRegisterGuardTest.php::testHealthReports503WhenOpenRegisterAbsent` covers OpenRegister not being installed at all, where integriq answers 503 itself

#### Scenario: database failure reports error

- **GIVEN** the database connection fails entirely
- **WHEN** the health endpoint is called
- **THEN** the status is `error` and the answer is HTTP 503.
- @e2e exclude covered by `tests/vitest/observabilityManifest.spec.js::answers by the ADR-006 policy, so a failed database check is a 503` (vitest) and, in ConductionNL/openregister, `tests/Unit/AppHost/Observability/HealthCheckExecutorTest.php::testCriticalFailureUnderAdr006Yields503`

#### Scenario: readiness probe reacts to error status

- **GIVEN** a Kubernetes readiness probe is configured to use the health endpoint
- **WHEN** the status is "error"
- **THEN** Kubernetes marks the pod as not ready and stops routing traffic to it, because the answer is HTTP 503.
- @e2e exclude Kubernetes behaviour outside the app; the 503 it relies on is covered by the database failure scenario's tests

### Requirement: Circuit Breaker State Gauge (REQ-PROM-011)

The app MUST expose `integriq_circuit_breaker_state` as a gauge with
label `source` (the Source's `name`), queried directly from the
`openconnector_sources` table's `circuitBreakerState`/`circuitBreakerFailureCount`
columns (same query-time pattern as `REQ-PROM-004`'s `integriq_sources_total`
— no new join, no new table). The value MUST be `1` when
`circuitBreakerState = 'open'` and `0` when `closed`. Sources with no
`circuitBreakerState` set (not yet evaluated, or `retryPolicy`/breaker never
configured) MUST be reported as `0` (closed).

#### Scenario: an open breaker is reported as 1

@e2e exclude A metrics provider read by a scraper, not a browser journey. `IntegriqMetricsProviderTest::testGaugeReportsOneForOpenAndZeroForClosedAndUnset` (phpunit) reports 1 for a source whose breaker is open.

- **GIVEN** a Source named "kvk-api" with `circuitBreakerState = 'open'`
- **WHEN** the metrics endpoint is called
- **THEN** the output includes `integriq_circuit_breaker_state{source="kvk-api"} 1`
- @e2e exclude covered by `tests/Unit/Observability/IntegriqMetricsProviderTest.php::testGaugeReportsOneForOpenAndZeroForClosedAndUnset` (phpunit)

#### Scenario: a closed breaker is reported as 0

@e2e exclude A metrics provider read by a scraper, not a browser journey. `IntegriqMetricsProviderTest::testGaugeReportsOneForOpenAndZeroForClosedAndUnset` (phpunit) reports 0 for a source whose breaker is closed.

- **GIVEN** a Source named "brp-api" with `circuitBreakerState = 'closed'`
- **WHEN** the metrics endpoint is called
- **THEN** the output includes `integriq_circuit_breaker_state{source="brp-api"} 0`
- @e2e exclude covered by `tests/Unit/Observability/IntegriqMetricsProviderTest.php::testGaugeReportsOneForOpenAndZeroForClosedAndUnset` (phpunit)

#### Scenario: a source with no breaker state defaults to closed

@e2e exclude A metrics provider read by a scraper, not a browser journey. `IntegriqMetricsProviderTest::testGaugeReportsOneForOpenAndZeroForClosedAndUnset` (phpunit) reports 0 for a source that never had a breaker evaluation.

- **GIVEN** a Source that has never had a breaker evaluation recorded
- **WHEN** the metrics endpoint is called
- **THEN** the output includes `integriq_circuit_breaker_state{source="<name>"} 0`
- @e2e exclude covered by `tests/Unit/Observability/IntegriqMetricsProviderTest.php::testGaugeReportsOneForOpenAndZeroForClosedAndUnset` (phpunit); a source with no state is reported as 0

#### Scenario: metrics query failure falls back to zero

- **GIVEN** database access fails for the circuit-breaker-state query
- **WHEN** the metrics endpoint collects this metric
- **THEN** a zero-value fallback is emitted with a warning logged, and the
  overall endpoint still returns HTTP 200 (degraded-but-not-broken, per
  REQ-PROM-001's partial-failure scenario)
- @e2e exclude covered by `tests/Unit/Observability/IntegriqMetricsProviderEdgesTest.php::testAFailingCircuitBreakerQueryIsLogged` (phpunit); one zero sample and the warning; the provider does not throw

### Requirement: Per-API-Product request and error gauges (REQ-PROM-012)

The app MUST expose `integriq_api_product_requests_total` as a gauge
with labels `product` (the `api_product`'s `productSlug`) and `status`
(HTTP status code), and `integriq_api_product_errors_total` as a gauge
with label `product`, both computed declaratively from inbound `call_log`
rows carrying a `product` uuid (`endpoint-runtime` `REQ-EP-009`), the same
`source.kind: "tableCount"` + `groupBy` mechanism that already produces
`calls_total{status,direction}` (`REQ-PROM-005`) — extended with a `product`
label, resolved from the `call_log.product` uuid to its `productSlug` via
the existing label-resolution join pattern.

#### Scenario: request counts exposed per product and status

- GIVEN 40 inbound `call_log` rows for product `woo-publications` with status 200 and 3 with status 429
- WHEN the metrics endpoint is called
- THEN the output includes `integriq_api_product_requests_total{product="woo-publications",status="200"} 40` and `...{product="woo-publications",status="429"} 3`

#### Scenario: error count reflects statusCode >= 400 rows

@e2e exclude A metrics provider read by a scraper, not a browser journey. `IntegriqMetricsProviderTest::testErrorsGaugeCountsOnlyErrorStatusRows` (phpunit) counts only the rows with an error status.

- GIVEN a product with 100 inbound rows, 5 with `statusCode >= 400`
- WHEN the metrics endpoint is called
- THEN `integriq_api_product_errors_total{product="<slug>"} 5`

#### Scenario: a product with no inbound traffic emits a zero placeholder

- GIVEN an `api_product` with no inbound `call_log` rows yet
- WHEN the metrics endpoint is called
- THEN `integriq_api_product_requests_total{product="<slug>",status="200"} 0` is emitted, consistent with every other `REQ-PROM-*` zero-placeholder scenario

### Requirement: Per-API-Product latency percentile gauges (REQ-PROM-013)

The app MUST expose `integriq_api_product_latency_seconds` as a gauge
with labels `product` and `quantile` (`0.5`|`0.95`|`0.99`), produced by the
`IntegriqMetricsProvider` `IMetricsProvider` escape hatch (the same
mechanism `circuit_breaker_state` uses, `REQ-PROM-011`) — a percentile
cannot be expressed by the declarative `tableCount`/`objectCount` `groupBy`
vocabulary used by `REQ-PROM-012`, since it requires sorting values within a
group rather than counting rows. Per product, the provider MUST read at
most the most recent 1000 inbound `call_log` rows carrying that product's
uuid and compute p50/p95/p99 from their `responseTime` values (milliseconds,
converted to seconds for the gauge per Prometheus convention).

#### Scenario: latency gauge exposes p50/p95/p99 per product

@e2e exclude A metrics provider read by a scraper, not a browser journey. `IntegriqMetricsProviderTest::testLatencyGaugeComputesPercentilesPerProduct` (phpunit) computes the three percentiles per product, and `IntegriqMetricsProviderEdgesTest::testLatencyIsBoundedToTheLast1000ResponseTimes` bounds the sample to the last 1000 response times.

- GIVEN a product's 1000 most recent inbound `call_log` rows with `responseTime` ranging 10-500ms
- WHEN the metrics endpoint is called
- THEN the output includes `integriq_api_product_latency_seconds{product="<slug>",quantile="0.5"}`, `...quantile="0.95"`, and `...quantile="0.99"` reflecting those percentiles in seconds

#### Scenario: a product with no traffic reports zero latency, not a missing series

@e2e exclude A metrics provider read by a scraper, not a browser journey. `IntegriqMetricsProviderTest::testLatencyGaugeReportsZeroForTrafficFreeProduct` (phpunit) reports zero for a product with no inbound rows.

- GIVEN a product with zero inbound `call_log` rows
- WHEN the metrics endpoint is called
- THEN all three quantile samples for that product are emitted as `0`, not omitted

#### Scenario: provider query failure falls back to zero, degraded not broken

@e2e exclude A metrics provider read by a scraper, not a browser journey. `IntegriqMetricsProviderTest::testLatencyGaugeQueryFailureFallsBackToZero` (phpunit) falls back to zero when the percentile query fails, and `IntegriqMetricsProviderEdgesTest::testAFailingLatencyQueryIsLogged` sees the failure logged.

- GIVEN the `call_log` query for a product's percentile computation raises an exception
- WHEN the metrics endpoint collects this metric
- THEN a zero-value fallback is emitted with a warning logged, and the overall endpoint still returns HTTP 200 (same degraded-but-not-broken contract as `REQ-PROM-001`'s partial-failure scenario and `REQ-PROM-011`'s query-failure scenario)

#### Scenario: percentile computation stays within the scrape performance budget

- GIVEN 50 active `api_product` rows each with up to 1000 inbound rows
- WHEN the metrics endpoint is called
- THEN percentile computation for all products completes within the existing `REQ-PROM-001` 500ms budget (bounded row count per product, in-memory sort, no additional joins)

## Data Model

No new data model entities are required. Metrics are computed at query time from existing Integriq tables:
- `openconnector_sources` (type column for source counts)
- `openconnector_call_logs` (status_code column for call counts)
- `openconnector_synchronizations` (total count)
- `openconnector_synchronization_logs` (result column for sync run counts)
- `openconnector_endpoints` (total count)
- `openconnector_jobs` (total count)
- `openconnector_job_logs` (status for job run counts)
- `openconnector_mappings` (total count)
- `openconnector_rules` (total count)

## Current Implementation Status

### Implemented
- **MetricsController** (`lib/Controller/MetricsController.php`): Fully implemented with `index()` method returning Prometheus text format. Exposes `integriq_info`, `integriq_up`, `integriq_sources_total` (by type), `integriq_calls_total` (by status), `integriq_synchronizations_total`, and `integriq_synchronization_runs_total` (by status). Uses IDBConnection query builder for all database queries with proper error handling and zero-value fallbacks.
- **HealthController** (`lib/Controller/HealthController.php`): Fully implemented with `index()` method returning JSON health status. Checks database connectivity (SELECT 1) and sources table accessibility (COUNT from sources). Returns `{"status": "ok"|"degraded"|"error", "checks": {...}}`.
- **Route registration**: Both endpoints are registered and accessible at their respective paths.

### Not implemented
- **Endpoint metrics** (REQ-PROM-007): No endpoint hit tracking. Would require adding a counter mechanism to EndpointService.
- **Job queue metrics** (REQ-PROM-008): No job run counting from job_logs table.
- **Mapping/rule metrics** (REQ-PROM-009): No mapping or rule count metrics.
- **Request duration histogram** (from original spec): No latency tracking -- would require middleware or CallService instrumentation.
- **Critical source reachability** in health check: Only database and table checks are implemented.
- **Admin authentication enforcement**: The `@NoCSRFRequired` annotation is present but explicit admin-only access control is not enforced beyond standard Nextcloud route authentication.

## Standards & References

- **Prometheus text exposition format**: https://prometheus.io/docs/instrumenting/exposition_formats/
- **OpenMetrics specification**: https://openmetrics.io/
- **Nextcloud server monitoring patterns**: Nextcloud's own `status.php` and OCS monitoring endpoints.
- **OpenRegister MetricsService and HeartbeatController**: Reference implementation in the sibling app OpenRegister.

## Specificity Assessment

Highly specific -- metric names, types, and labels are fully defined. The core implementation already exists in MetricsController and HealthController. Remaining work is incremental: adding endpoint/job/mapping counters and optionally request duration histograms.
