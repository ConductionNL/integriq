---
status: implemented
retrofit: true
---

# Consumer and Webhook Management

## Purpose

Integriq exposes two related UI sections — **Consumers** and **Webhooks** —
that allow administrators to configure inbound access policies. A Consumer
describes an external system that is permitted to call Integriq's endpoints,
including its authorization type and allowed domains. Webhooks share the same
underlying schema (`consumer`) and surface but are presented separately for
clarity. This spec covers the observable browser UI behaviour and the backend
authentication enforcement (covered by PHPUnit/Newman). It is a retrofit spec.

## Requirements

### Requirement: Consumer Management UI (REQ-CON-UI-001)

Integriq MUST provide a Consumers section in its SPA where administrators can browse,
create, edit, and delete consumer configurations.

The create/edit form SHALL expose every authorable consumer property — name, description,
allowed domains, allowed IPs, authorization type, authorization configuration, rate limit and
quota — in a declared order. Display order, labels and help text for the schema-reading
surfaces (the consumer detail page's data widget and detail grid) SHALL come from the
`consumer` schema, not from the page's manifest entry.

The two allowlist properties SHALL be authored as multi-value lists that persist as JSON
arrays of strings. The form MUST NOT persist an empty array for either one: an empty array is
a configured allowlist that admits nobody (`REQ-CON-SCOPE-001`), so emitting one where the
operator expressed no restriction would reject every inbound request. An allowlist left empty,
or emptied of its last entry, SHALL persist as absent — the unrestricted state.

Authorization type SHALL be presented as a select over the types the app offers, and a stored
value outside that set SHALL be displayed rather than blanked, so saving an unrelated field
cannot silently rewrite it. The type list SHALL NOT be declared as a schema `enum`, which is
enforced on save and would make existing rows unsaveable.

#### Scenario: consumers list page mounts and shows content

@e2e tests/e2e/spec-coverage/consumer-management.spec.ts
- GIVEN an authenticated admin visits the integriq app
- WHEN they navigate to the Consumers section via the sidebar nav or direct URL `/apps/integriq/consumers`
- THEN the Consumers index page renders inside the main content area with content visible
- @e2e tests/e2e/spec-coverage/consumer-management.spec.ts

#### Scenario: add consumer button opens the creation modal

@e2e tests/e2e/spec-coverage/consumer-management.spec.ts
- GIVEN the Consumers index page is loaded
- WHEN the user clicks the "Add Item" button
- THEN a modal or dialog opens containing the consumer creation form
- @e2e tests/e2e/spec-coverage/consumer-management.spec.ts

#### Scenario: every authorable property is on the form

@e2e tests/e2e/consumer-editor-form.spec.ts
- WHEN the user opens "+ Add" on the Consumers index
- THEN the form renders name, description, allowed domains, allowed IPs, authorization type,
  authorization configuration, rate limit and quota — in that order, taken from the schema's
  `order`, not alphabetically
- @e2e tests/e2e/consumer-editor-form.spec.ts

#### Scenario: a consumer created without an allowlist is unrestricted

@e2e tests/e2e/consumer-editor-form.spec.ts
- GIVEN the create form, with both allowlist inputs left empty
- WHEN the operator saves
- THEN the persisted consumer has NO `domains` and NO `ips` value — not an empty array
- AND inbound calls from any source SHALL NOT be rejected on source-scope grounds
- @e2e tests/e2e/consumer-editor-form.spec.ts

#### Scenario: removing the last allowlist entry stops restricting rather than denying all

@e2e tests/e2e/consumer-allowlist-edit.spec.ts
- GIVEN a consumer with one allowed domain
- WHEN the operator removes that entry and saves
- THEN the save sends `domains: null` (an edit saves only the keys that changed, so leaving the key out would keep the stored list) and the persisted `domains` is empty, so the consumer becomes unrestricted
- AND it does NOT become an empty allowlist that rejects every request
- @e2e tests/e2e/consumer-allowlist-edit.spec.ts

#### Scenario: allowlist entries persist as an array, not a joined string

@e2e tests/e2e/consumer-editor-form.spec.ts
- GIVEN the create form
- WHEN the operator enters two domains as separate entries and saves
- THEN `domains` persists as a two-element array of strings, which is the shape
  `ConsumerScopeService::isAllowed()` reads
- @e2e tests/e2e/consumer-editor-form.spec.ts

#### Scenario: a legacy comma-joined allowlist is repaired on save

- GIVEN a consumer whose `domains` was written by the pre-cutover editor as the single string
  `"example.com, example.org"` — a value that matched nothing at run time
- WHEN the operator opens that consumer and saves it
- THEN `domains` persists as `["example.com", "example.org"]`
- @e2e exclude covered by `tests/vitest/consumerDraft.spec.js::splits a legacy comma-joined string` (vitest); normaliseList splits the pre-cutover string into trimmed entries; consumerDraftFromItem and buildConsumerPayload both pass domains through it, so the next save persists the array

#### Scenario: the type select preserves an off-list value

@e2e tests/e2e/consumer-editor-form.spec.ts
- WHEN a consumer holds an authorization type the picker does not offer
- THEN the select displays that stored value instead of reading as unset, and saving the
  consumer does not silently replace it
- @e2e tests/e2e/consumer-editor-form.spec.ts

### Requirement: Webhook Management UI (REQ-WBHK-UI-001)

Integriq MUST provide a Webhooks section in its SPA where administrators can
browse, create, edit, and delete webhook consumers.

#### Scenario: webhooks list page mounts and shows content

@e2e tests/e2e/spec-coverage/consumer-management.spec.ts
- GIVEN an authenticated admin visits the integriq app
- WHEN they navigate to the Webhooks section via the sidebar nav or direct URL `/apps/integriq/webhooks`
- THEN the Webhooks index page renders inside the main content area with content visible
- @e2e tests/e2e/spec-coverage/consumer-management.spec.ts

#### Scenario: add webhook button opens the creation modal

@e2e tests/e2e/spec-coverage/consumer-management.spec.ts
- GIVEN the Webhooks index page is loaded
- WHEN the user clicks the "Add Item" button
- THEN a modal or dialog opens containing the webhook/consumer creation form
- @e2e tests/e2e/spec-coverage/consumer-management.spec.ts

### Requirement: Consumer authentication enforcement (REQ-CON-001)

The system SHALL enforce consumer-level authentication on inbound calls to
Integriq endpoints by resolving the `consumer` record associated with the
request and checking that the caller's credentials match the configured
`authorizationType` (none, apiKey, jwt, basic, oauth2). Requests failing
consumer auth SHALL receive HTTP 401 (or HTTP 403 when the credential is absent
on a protected endpoint).

For `authorizationType: apiKey`, the system SHALL resolve the `consumer` whose
`authorizationConfiguration.apiKey` matches the presented key under a
constant-time comparison, and SHALL record it as the resolved consumer for the
request (so its `rateLimit`/`quota` apply per `REQ-CON-RL-002`, and its source
allowlist applies per `REQ-CON-SCOPE-001`). A presented key
that matches no such consumer (and no rule-inline key) SHALL be rejected
fail-closed; an empty presented key SHALL never match. This enforcement is
additive to, and does not regress, the pre-existing rule-inline key path.

Source-scope restriction of an authenticated consumer is NOT part of this
requirement; it is specified by `REQ-CON-SCOPE-001`, which runs after this one.


#### Scenario: missing API key is rejected

- **GIVEN** a consumer with `authorizationType: apiKey`
- **WHEN** a request arrives without a matching API key header
- **THEN** the response is HTTP 401 (or 403 when the credential is absent)
- @e2e exclude covered by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeApiKeyTest.php::testMissingApiKeyIsRejected` (phpunit); backend behaviour with no browser surface

#### Scenario: a valid Consumer apiKey authenticates and resolves the consumer

- **GIVEN** a consumer with `authorizationType: apiKey` and a configured
  `authorizationConfiguration.apiKey`
- **WHEN** a request presents that exact key on the configured header
- **THEN** authentication passes AND that consumer is the resolved consumer for
  the request
- @e2e exclude covered by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeApiKeyTest.php::testValidConsumerApiKeyAuthenticatesAndResolvesConsumer` (phpunit); backend behaviour with no browser surface

#### Scenario: a wrong API key is rejected

- **GIVEN** a consumer with `authorizationType: apiKey` and a configured apiKey
- **WHEN** a request presents a different key
- **THEN** the response is HTTP 401 AND no consumer is resolved AND no data is served
- @e2e exclude covered by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeApiKeyTest.php::testWrongApiKeyIsRejected` (phpunit); backend behaviour with no browser surface

#### Scenario: a non-apiKey consumer is never matched via the apiKey path

- **GIVEN** a consumer whose `authorizationType` is not `apiKey`
- **WHEN** a request presents a key equal to a value in that consumer's config
- **THEN** the apiKey path does not authenticate it
- @e2e exclude covered by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeApiKeyTest.php::testNonApiKeyConsumerIsIgnored` (phpunit); backend behaviour with no browser surface

#### Scenario: authorizationType none passes regardless of headers

- **GIVEN** a consumer with `authorizationType: none`
- **WHEN** any request arrives on a matched endpoint
- **THEN** auth passes regardless of headers

### Requirement: Consumer source-scope enforcement (REQ-CON-SCOPE-001)

For an inbound endpoint request that resolved a `consumer` (`REQ-CON-001`), the
system MUST enforce that consumer's configured source allowlist AFTER
authentication has passed and BEFORE the inbound rate limit (`REQ-CON-RL-002`),
so an out-of-scope caller is rejected without consuming rate-limit budget. The
control MUST fail closed: a source that does not match a configured allowlist
MUST receive HTTP 403.

The allowlist is the union of two optional `consumer` fields: `ips` (exact IPv4/
IPv6 addresses and CIDR ranges) and `domains` (hostname patterns — exact, or a
suffix wildcard `*.example.com` which also matches the apex `example.com`). When
**neither** field is configured the consumer is unrestricted; this MUST NOT change
the behaviour of any consumer that does not set them. When **either** is
configured, the request's source MUST match at least one entry across both lists.
A configured-but-empty list contributes no entries and therefore MUST NOT
allow-all. Malformed entries MUST be ignored rather than treated as wildcards, and
an IPv4 source MUST NOT match an IPv6 range or vice versa.

The client IP MUST be derived the way Nextcloud derives it
(`IRequest::getRemoteAddress()`, which honours the instance's `trusted_proxies` /
`forwarded_for_headers` configuration). The system MUST NOT derive it from a raw
`X-Forwarded-For`, `CF-Connecting-IP`, or any other caller-supplied header, since
an allowlist keyed on caller-controlled input is spoofable and therefore not a
control at all. On a deployment without `trusted_proxies` configured this yields
the proxy's address — the allowlist then over-rejects (fails closed), which is
accepted and documented rather than worked around by trusting headers.

`domains` MUST be matched against the forward-confirmed reverse DNS of the client
IP (PTR-resolve, then require the hostname to forward-resolve back to that same
IP). It MUST NOT be matched against `Origin`, `Referer`, or `Host`, which the
caller controls.

A request that resolved no consumer has no consumer allowlist to apply and is not
subject to this requirement.

@e2e exclude backend admission control on transport-layer facts (client IP, DNS) — covered by PHPUnit, no browser UI

#### Scenario: a source IP outside a configured allowlist is forbidden

@e2e exclude A server-side gate on inbound requests, not a browser journey. `ConsumerScopeServiceTest::testIpOutsideConfiguredAllowlistIsRejected` (phpunit) rejects an address that matches no entry, and `EndpointServiceConsumerScopeTest::testUnlistedSourceIsForbiddenByTheRuntime` (phpunit) shows a rejection becoming HTTP 403 with `source_not_allowed`. That the endpoint target does not run is not asserted separately.

- **GIVEN** a consumer with `ips` configured
- **WHEN** a request arrives from an IP matching no entry
- **THEN** the response is HTTP 403 and the endpoint target does not run
- @e2e exclude covered by `tests/Unit/Service/ConsumerScopeServiceTest.php::testIpOutsideConfiguredAllowlistIsRejected` and `tests/Unit/Service/EndpointServiceConsumerScopeTest.php::testUnlistedSourceIsForbiddenByTheRuntime` (phpunit); backend behaviour with no browser surface

#### Scenario: unlisted domain is forbidden

@e2e exclude A server-side gate on inbound requests, not a browser journey. `ConsumerScopeServiceTest::testDomainOutsideConfiguredAllowlistIsRejected` (phpunit) rejects a client whose confirmed hostname is not listed; the 403 itself is shown for the IP case by `EndpointServiceConsumerScopeTest::testUnlistedSourceIsForbiddenByTheRuntime`, which uses the same gate.

- **GIVEN** a consumer with allowed `domains` configured
- **WHEN** a request originates from an unlisted domain
- **THEN** the response is HTTP 403
- @e2e exclude covered by `tests/Unit/Service/ConsumerScopeServiceTest.php::testDomainOutsideConfiguredAllowlistIsRejected` (phpunit); backend behaviour with no browser surface

#### Scenario: a consumer with no allowlist is unrestricted

@e2e exclude A server-side gate on inbound requests, not a browser journey. `ConsumerScopeServiceTest::testConsumerWithoutAllowlistIsUnrestricted` (phpunit) lets a consumer with neither `ips` nor `domains` through.

- **GIVEN** a consumer with neither `ips` nor `domains` configured
- **WHEN** a request arrives from any source
- **THEN** the request SHALL NOT be rejected on source-scope grounds
- @e2e exclude covered by `tests/Unit/Service/ConsumerScopeServiceTest.php::testConsumerWithoutAllowlistIsUnrestricted` (phpunit); backend behaviour with no browser surface

#### Scenario: an empty-but-configured allowlist does not allow everything

@e2e exclude A server-side gate on inbound requests, not a browser journey. `ConsumerScopeServiceTest::testEmptyButPresentAllowlistDoesNotAllowAll` (phpunit) rejects a consumer whose list is present but empty, and `testMalformedAllowlistEntriesAreIgnoredNotAllowAll` does the same for entries that are not usable.

- **GIVEN** a consumer whose `ips` (or `domains`) is present but empty
- **WHEN** a request arrives from any source
- **THEN** the response is HTTP 403
- @e2e exclude covered by `tests/Unit/Service/ConsumerScopeServiceTest.php::testEmptyButPresentAllowlistDoesNotAllowAll` (phpunit); backend behaviour with no browser surface

#### Scenario: a forged forwarded header cannot satisfy the allowlist

@e2e exclude A server-side gate on inbound requests, not a browser journey. `ConsumerScopeServiceTest::testForwardedHeaderCannotSpoofTheAllowlist` (phpunit) reads the address only from `getRemoteAddress()` and rejects an unlisted one that carries a forged `X-Forwarded-For`. Which proxies Nextcloud trusts is core's setting and is not driven here.

- **GIVEN** a consumer with `ips` configured
- **WHEN** a request arrives from an unlisted address carrying an
  `X-Forwarded-For` naming an allowed address, from an untrusted proxy
- **THEN** the response is HTTP 403
- @e2e exclude covered by `tests/Unit/Service/ConsumerScopeServiceTest.php::testForwardedHeaderCannotSpoofTheAllowlist` (phpunit); backend behaviour with no browser surface

#### Scenario: reverse DNS that does not forward-confirm cannot satisfy domains

@e2e exclude A server-side gate on inbound requests, not a browser journey. `ConsumerScopeServiceTest::testUnconfirmedReverseDnsIsRejected` (phpunit) rejects a client whose reverse name is not confirmed by a forward lookup. The lookups themselves are faked there.

- **GIVEN** a consumer with `domains` configured
- **WHEN** a request arrives from an IP whose PTR claims a listed hostname, but
  that hostname does not forward-resolve back to that IP
- **THEN** the response is HTTP 403
- @e2e exclude covered by `tests/Unit/Service/ConsumerScopeServiceTest.php::testUnconfirmedReverseDnsIsRejected` (phpunit); backend behaviour with no browser surface

#### Scenario: the scope gate runs before the rate limiter

@e2e exclude A server-side gate on inbound requests, not a browser journey. `EndpointServiceConsumerScopeTest::testScopeGateIsReachedFromTheDispatchPath` (phpunit) gives a consumer both an `ips` allowlist and a `rateLimit`, sends an unlisted source through the dispatch path, expects HTTP 403 and asserts the rate limiter is never called, so no budget is spent.

- **GIVEN** a consumer with a configured allowlist and a configured `rateLimit`
- **WHEN** a request arrives from an unlisted source
- **THEN** the response is HTTP 403 and the request SHALL NOT be counted against
  the consumer's rate limit

### Requirement: Consumer rate-limit and quota configuration (REQ-CON-RL-001)

The `consumer` schema MUST accept two optional configuration objects:
`rateLimit` = `{requestsPerWindow: int > 0, windowSeconds: int > 0}` (a
short-window burst limiter) and `quota` = `{limit: int > 0, period: one of
"hour" | "day" | "month"}` (a longer-horizon fair-use cap). Both are optional
and independent; when a field is absent the corresponding limit is unlimited.
Adding these fields MUST NOT change the behaviour of any existing consumer that
does not set them.

@e2e exclude backend schema configuration — covered by PHPUnit, no browser UI

#### Scenario: a consumer without rate-limit or quota is unlimited

- **GIVEN** a consumer whose `rateLimit` and `quota` are both absent
- **WHEN** it calls an endpoint any number of times
- **THEN** no request SHALL be throttled on rate-limit or quota grounds
- @e2e exclude covered by `tests/Unit/Service/RateLimit/InboundRateLimitServiceTest.php::testUnlimitedWhenUnconfigured` (phpunit); with neither limit configured the decision is allowed and carries no headers; backend behaviour with no browser surface

#### Scenario: rate-limit and quota are independent

- **GIVEN** a consumer with only `rateLimit` set (no `quota`)
- **WHEN** it calls within the window limit
- **THEN** no quota check SHALL reject the call
- @e2e exclude covered by `tests/Unit/Service/RateLimit/InboundRateLimitServiceTest.php::testRateLimitAndQuotaAreIndependent` (phpunit); ten calls with only a rateLimit are all allowed with no rejection reason; backend behaviour with no browser surface

### Requirement: Inbound rate-limit enforcement after authentication (REQ-CON-RL-002)

For an inbound endpoint request, the system MUST enforce the resolved
consumer's `rateLimit` and `quota` AFTER authentication has passed
(`REQ-CON-001`) and BEFORE the endpoint's rules or target run. A request that
exceeds `rateLimit.requestsPerWindow` within the current `windowSeconds` window
MUST receive HTTP 429. A request that exceeds `quota.limit` within the current
`period` MUST receive HTTP 429 until the period rolls over. Rate-limit
enforcement MUST NOT run before authentication: an unauthenticated caller MUST
receive the auth failure (401/403), never a 429. Counters MUST be maintained
atomically and shared across web workers (distributed cache atomic increment),
and short-window keys MUST self-expire on TTL so they do not accumulate.

Enforcement MUST be independent of which `authorizationType` resolved the
consumer: a consumer resolved via the apiKey path is subject to exactly the same
limit as one resolved via the JWT path, so a caller cannot obtain an unlimited
budget by choosing an auth type.

Where a request authenticates a **Nextcloud user** rather than a consumer (the
endpoint's rule-inline `keys` map, or `basic`/`oauth` against the endpoint's
user/group lists), no `consumer` record — and therefore no consumer `rateLimit` —
exists to apply, and this requirement does not govern it. Such requests remain
subject to Nextcloud's own authentication and brute-force protections. This
boundary is deliberate: the alternative would be inventing an anonymous limit with
no configuration surface to set it from.

@e2e exclude backend enforcement + concurrency — covered by PHPUnit/Newman, no browser UI

#### Scenario: an apiKey-resolved consumer over its rate limit is throttled

- **GIVEN** a consumer with `authorizationType: apiKey` and a configured `rateLimit`
- **WHEN** it exceeds `requestsPerWindow` within the window
- **THEN** the response is HTTP 429, keyed on that consumer — choosing apiKey auth
  over jwt SHALL NOT yield an unlimited budget
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceConsumerScopeTest.php::testApiKeyResolvedConsumerOverItsRateLimitIsThrottled` (phpunit); backend behaviour with no browser surface

#### Scenario: over the short-window limit returns 429

- **GIVEN** a consumer with `rateLimit {requestsPerWindow: 2, windowSeconds: 60}`
- **WHEN** it makes 3 requests within the same 60-second window
- **THEN** the first 2 SHALL succeed and the 3rd SHALL receive HTTP 429
- @e2e exclude covered by `tests/Unit/Service/RateLimit/InboundRateLimitServiceTest.php::testOverLimitReturns429WithRetryAfter` (phpunit), where the first two calls are allowed and the third is rejected with a Retry-After header, and `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testOverTierRequestReturns429WithRetryAfter` (phpunit), where a rejected decision becomes HTTP 429; backend behaviour with no browser surface

#### Scenario: over the quota returns 429 until the period rolls over

- **GIVEN** a consumer with `quota {limit: 100, period: "day"}` that has already
  made 100 requests today
- **WHEN** it makes another request the same day
- **THEN** the response SHALL be HTTP 429
- **AND** after the day rolls over the quota counter SHALL reset and requests
  SHALL succeed again
- @e2e exclude partly covered by `tests/Unit/Service/RateLimit/InboundRateLimitServiceTest.php::testOverQuotaReturns429` (phpunit): the call past the quota is rejected with reason quota and a Retry-After header. That the counter resets when the period rolls over is not asserted yet; backend behaviour with no browser surface

#### Scenario: rate limiting never precedes authentication

- **GIVEN** an endpoint whose consumer has a `rateLimit` configured
- **WHEN** a request arrives without valid credentials
- **THEN** the response SHALL be the authentication failure (401/403), not 429
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceConsumerScopeTest.php::testAnAuthenticationRefusalIsAnsweredBeforeTheRateLimit` and `tests/Unit/Service/EndpointServiceConsumerScopeTest.php::testAPassedAuthenticationReachesTheRateLimit` (phpunit); a before-rule 401 is the answer and the limiter is never asked, while the same consumer after a passing rule is throttled

#### Scenario: counters are correct under concurrency

- **GIVEN** a consumer with `rateLimit {requestsPerWindow: 5, windowSeconds: 60}`
- **WHEN** 20 requests arrive concurrently across multiple workers
- **THEN** exactly 5 SHALL succeed and 15 SHALL receive HTTP 429 (atomic
  increment — no over-admission)
- @e2e exclude backend concurrency — covered by PHPUnit

### Requirement: IETF RateLimit response headers (REQ-CON-RL-003)

The endpoint response MUST carry IETF RateLimit headers whenever the resolved consumer has a `rateLimit` configured.
Specifically, such a response MUST include `RateLimit-Limit`,
`RateLimit-Remaining`, and `RateLimit-Reset` (seconds until the window resets),
per `draft-ietf-httpapi-ratelimit-headers`. A 429 response (rate-limit or quota)
MUST additionally carry a `Retry-After` header. A consumer with no `rateLimit`
configured MUST NOT receive these headers.

@e2e exclude backend response headers — covered by Newman, no browser UI

#### Scenario: under-limit responses expose the remaining budget

- **GIVEN** a consumer with `rateLimit {requestsPerWindow: 10, windowSeconds: 60}`
  that has made 3 requests this window
- **WHEN** it makes a 4th request
- **THEN** the response SHALL include `RateLimit-Limit: 10`,
  `RateLimit-Remaining: 6`, and a `RateLimit-Reset` in seconds
- @e2e exclude backend response headers — covered by Newman

#### Scenario: a 429 carries Retry-After

- **GIVEN** a consumer that has exceeded its `rateLimit`
- **WHEN** it makes another request
- **THEN** the 429 response SHALL include a `Retry-After` header
- @e2e exclude backend response headers — covered by Newman

### Requirement: Rate-limit rejections are observable (REQ-CON-RL-004)

An inbound 429 caused by consumer rate-limit or quota MUST be recorded on the
inbound observability surface. The existing `prometheus-metrics` 429 counter
MUST distinguish inbound consumer throttling from outbound source backoff via a
`direction` label (`inbound` | `outbound`); no separate metric is introduced.

@e2e exclude backend metrics — covered by PHPUnit, no browser UI

#### Scenario: inbound throttle increments the 429 counter with direction=inbound

- **GIVEN** a consumer that is rate-limited on an inbound call
- **WHEN** the 429 is returned
- **THEN** the 429 metric counter SHALL increment with label `direction=inbound`
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testRecordInboundThrottleWritesPastRbac` (phpunit); the 429 is recorded as an inbound call_log row, the source of the direction label; backend behaviour with no browser surface

### Requirement: Rate-limit and quota configuration UI (REQ-CON-RL-005)

The Consumer editor in the *Consumers* section MUST let an operator configure a consumer's
`rateLimit` (requests per window + window seconds) and `quota` (limit + period) alongside the
authentication configuration it already renders. Leaving the inputs empty MUST persist an
unlimited (absent) configuration.

Each block's two halves SHALL be authored as typed fields — two positive integers for
`rateLimit`, a positive integer and a period for `quota` — not as a raw JSON object. A block
with only one half supplied MUST persist as unlimited rather than as a partial block, since
neither half alone defines a limiter. Clearing a previously configured block MUST persist an
explicit null, which is what removes it on update.

#### Scenario: an operator sets a rate limit on a consumer

@e2e tests/e2e/consumer-editor-limits-credential.spec.ts
- **GIVEN** the Consumer editor for an existing consumer
- **WHEN** the operator enters a requests-per-window and window-seconds value and saves
- **THEN** the consumer's `rateLimit` SHALL be persisted and enforced on subsequent inbound calls
- @e2e tests/e2e/consumer-editor-limits-credential.spec.ts

#### Scenario: a half-filled rate limit persists as unlimited

@e2e tests/e2e/consumer-editor-form.spec.ts
- GIVEN the Consumer editor with a requests-per-window value but no window-seconds value
- WHEN the operator saves
- THEN `rateLimit` SHALL persist as null, and no request SHALL be throttled on rate-limit grounds
- @e2e tests/e2e/consumer-editor-form.spec.ts

#### Scenario: clearing a configured limiter removes it

@e2e tests/e2e/consumer-editor-form.spec.ts
- GIVEN a consumer with a configured `rateLimit`
- WHEN the operator empties both inputs and saves
- THEN `rateLimit` SHALL persist as null and the consumer SHALL become unlimited again
- @e2e tests/e2e/consumer-editor-form.spec.ts

### Requirement: apiKey consumer authentication MUST remain callable outside the endpoint-runtime dispatch path (REQ-CON-002)

`AuthorizationService::authorizeApiKey(string $header, array $keys)` MUST remain a public method on a
DI-injectable service (alongside its consumer-resolution behaviour, REQ-CON-001), callable by any
controller that needs to authenticate an inbound request against a `consumer` OR-object's
`authorizationConfiguration.apiKey` —
not refactored into a private helper reachable only from `EndpointsController`/`EndpointService`'s
dispatch path. A controller calling `authorizeApiKey()` directly (passing an empty `$keys` array when it
has no rule-inline keys of its own) MUST receive identical fail-closed, constant-time-comparison behaviour
to the endpoint-runtime call site: a presented key matching no `consumer` with `authorizationType = apiKey`
MUST throw `AuthenticationException`, and an empty presented key MUST never match.

#### Scenario: a non-endpoint-runtime controller authenticates via the same consumer apiKey path

- **GIVEN** a `consumer` with `authorizationType = 'apiKey'` and `authorizationConfiguration.apiKey =
  '<secret>'`
- **WHEN** a controller OTHER than `EndpointsController` calls `AuthorizationService::authorizeApiKey('<secret>',
  [])`
- **THEN** the call SHALL succeed and `getResolvedConsumer()` SHALL return that consumer — identical
  behaviour to the `endpoint-runtime`-mediated call site
- @e2e exclude backend service contract invoked from PHP, no browser UI — covered by PHPUnit

#### Scenario: an unmatched key fails closed identically regardless of caller

- **GIVEN** the same consumer
- **WHEN** a non-endpoint-runtime controller calls `authorizeApiKey('wrong-key', [])`
- **THEN** an `AuthenticationException` SHALL be thrown
- **AND** `getResolvedConsumer()` SHALL return `null`
- @e2e exclude backend service contract invoked from PHP, no browser UI — covered by PHPUnit

### Requirement: Consumer detail surfaces its API Product subscriptions (REQ-CON-SUB-001)

The Consumer detail view in the *Consumers* section MUST list the
consumer's `api_product_subscription` rows (product name, tier, status),
read-only, alongside the authentication and rate-limit/quota configuration
it already renders (`REQ-CON-RL-005`). This requirement adds visibility
only; subscription creation/approval happens on the API Products pages
(`api-product-gateway` `REQ-APG-003`/`REQ-APG-004`), not here.


#### Scenario: an operator sees a consumer's active and pending subscriptions

@e2e tests/e2e/consumer-subscriptions.spec.ts
- GIVEN a Consumer with one `active` subscription to "WOO Publications API" at tier `free` and one `pending_approval` subscription to "KVK Lookup API" at tier `gold`
- WHEN the operator opens that Consumer's detail view
- THEN both subscriptions are listed with their product name, tier, and status
- @e2e tests/e2e/consumer-subscriptions.spec.ts

#### Scenario: a consumer with no subscriptions shows an empty state

@e2e tests/e2e/consumer-subscriptions.spec.ts
- GIVEN a Consumer with no `api_product_subscription` rows
- WHEN the operator opens that Consumer's detail view
- THEN the subscriptions section renders an empty state, not an error
- @e2e tests/e2e/consumer-subscriptions.spec.ts

### Requirement: Per-product-tier policy takes precedence over the consumer-level rate limit (REQ-CON-SUB-002)

The inbound rate-limit/quota policy applied MUST be the subscription's tier
policy, not the Consumer's own `rateLimit`/`quota` (`REQ-CON-RL-001`), when
a request targets an `Endpoint` that belongs to an `api_product` and the
resolved consumer has an `active` `api_product_subscription` to that
product. The Consumer's own `rateLimit`/`quota` remains the
policy for every other endpoint the same consumer calls that is not part of
that product. This requirement states the precedence rule from the
Consumer's perspective; the resolution mechanism lives in `endpoint-runtime`
and is specified by `api-product-gateway` `REQ-APG-005`.

@e2e exclude backend precedence rule — covered by PHPUnit, no browser UI

#### Scenario: tier policy overrides the consumer's own rate limit on a product endpoint

- GIVEN a Consumer with `rateLimit {requestsPerWindow: 1000, windowSeconds: 60}` AND an `active` subscription to a product's `free` tier `{requestsPerWindow: 2, windowSeconds: 60}`
- WHEN that consumer calls the product's endpoint
- THEN the `free` tier's 2-requests-per-window limit is enforced, not the consumer's 1000-requests-per-window limit
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testOverTierRequestReturns429WithRetryAfter` (phpunit); a consumer limit of 1000 and a free tier of 2 reach the limiter as 2; backend behaviour with no browser surface

#### Scenario: the consumer's own rate limit still governs non-product endpoints

- GIVEN the same Consumer as above, also calling an unrelated `Endpoint` that belongs to no `api_product`
- WHEN that consumer calls the unrelated endpoint
- THEN the consumer's own `rateLimit {requestsPerWindow: 1000, windowSeconds: 60}` is enforced unchanged
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testNonProductEndpointUsesConsumerLevelPolicyUnchanged` (phpunit); an endpoint in no product reaches the limiter with the consumer's own 1000 limit; backend behaviour with no browser surface

### Requirement: The consumer credential is write-only in the editor (REQ-CON-UI-002)

The Consumer editor MUST open the credential field empty on edit and MUST NOT treat that empty
field as an instruction to clear the stored credential.

`authorizationConfiguration` is declared `writeOnly: true`, so OpenRegister strips it from every
API response — admin included — and the editor has no value to pre-fill. An untouched credential
MUST therefore be omitted from the update payload, so OpenRegister's save-side preserve rule
carries the stored value forward. Clearing MUST require a deliberate act that sends an explicit
null.

The credential field SHALL be shown only for an authorization type that carries a credential.
Selecting a type that carries none MUST persist a null credential, so a decommissioned key is
retired rather than left unreachable at rest.


#### Scenario: editing an unrelated field keeps the stored credential

@e2e tests/e2e/consumer-editor-form.spec.ts
- GIVEN a consumer with a stored `authorizationConfiguration.apiKey`
- WHEN the operator edits only its description and saves
- THEN the payload OMITS `authorizationConfiguration`
- AND the stored key still authenticates inbound calls afterwards
- @e2e tests/e2e/consumer-editor-form.spec.ts

#### Scenario: the credential field opens empty on edit

@e2e tests/e2e/consumer-editor-credential.spec.ts
- GIVEN a consumer with a stored credential
- WHEN the operator opens it for editing
- THEN the credential editor is empty, and its help text states that this is the write-only
  boundary rather than a missing value
- @e2e tests/e2e/consumer-editor-credential.spec.ts

#### Scenario: clearing the credential is explicit

- GIVEN a consumer with a stored credential
- WHEN the operator uses the clear control and saves
- THEN the payload carries `authorizationConfiguration: null` and the stored credential is removed
- @e2e exclude covered by `tests/vitest/consumerDraft.spec.js::sends an explicit null to clear the credential` (vitest); buildConsumerPayload with the clear control's null sends authorizationConfiguration: null, which OpenRegister stores as the removed credential; an untouched credential is omitted instead (OMITS the credential when it was not touched)

#### Scenario: switching to a credential-less type retires the credential

@e2e tests/e2e/consumer-editor-limits-credential.spec.ts
- GIVEN a consumer with `authorizationType: apiKey` and a stored key
- WHEN the operator changes the type to `none` and saves
- THEN the credential editor is no longer shown
- AND the payload carries `authorizationConfiguration: null`, so the key is not left stored and
  unreachable
- @e2e tests/e2e/consumer-editor-limits-credential.spec.ts

#### Scenario: invalid credential JSON blocks the save

@e2e tests/e2e/consumer-editor-form.spec.ts
- GIVEN the credential editor containing text that is not a JSON object
- WHEN the operator attempts to save
- THEN the save is refused with an inline parse error, rather than persisting a value the engine
  cannot read
- @e2e tests/e2e/consumer-editor-form.spec.ts

### Requirement: A signed webhook acts as its consumer's account (REQ-CM-020)

Every signed public webhook in `WebhookProfiles` MUST authenticate a delivery against its own consumer (`authorizationType` per webhook), read with an engine read. It MUST verify the signature header named in the consumer's `authorizationConfiguration` over the exact raw body. It MUST run every OpenRegister write as the account in the consumer's `userId`, inside `runAs()`, and restore the previous user afterwards. A bad signature MUST answer 401. A missing connection, a missing, unknown or disabled account, or an account without the profile's rights on its schema MUST answer 503 with `<channel>_<code>`, write nothing and alert the administrators. A write that OpenRegister refuses MUST answer 503 too. An upgrade MUST move a webhook's legacy source secret into its consumer, without an account. Ruben approved this model on 2026-10-04.

#### Scenario: A signed delivery without a session is stored as the consumer's account

- GIVEN a webhook consumer whose account may write the webhook's schema
- WHEN a correctly signed delivery arrives without a Nextcloud session
- THEN it is stored
- AND every write runs as that account
- @e2e exclude covered by `tests/Unit/Controller/XmlWebhooksConsumerTest.php::testASignedDeliveryIsStoredAsTheConnectionsAccount` (phpunit); backend behaviour with no browser surface

#### Scenario: A connection without a usable account refuses with 503

- GIVEN a webhook consumer without an account
- WHEN a correctly signed delivery arrives
- THEN the answer is 503 `<channel>_account_unavailable`
- AND nothing is written
- AND the administrators get one notification that names the webhook
- @e2e exclude covered by `tests/Unit/Controller/XmlWebhooksConsumerTest.php::testAConnectionWithoutAnAccountAnswers503` (phpunit); backend behaviour with no browser surface

#### Scenario: A wrong signature is refused with 401

- GIVEN a webhook consumer
- WHEN a delivery arrives signed with another secret
- THEN the answer is 401 and nothing is written
- @e2e exclude covered by `tests/Unit/Controller/XmlWebhooksConsumerTest.php::testAWrongSignatureAnswers401` (phpunit); backend behaviour with no browser surface

#### Scenario: A refused write is answered 503

- GIVEN a webhook consumer whose account OpenRegister refuses to let write
- WHEN a correctly signed delivery arrives
- THEN the answer is 503 `<channel>_delivery_not_stored`, never 200
- @e2e exclude covered by `tests/Unit/Controller/PeppolWebhookConsumerTest.php::testARefusedWriteAnswers503` (phpunit); a correctly signed Peppol delivery whose write OpenRegister refuses answers 503 peppol_delivery_not_stored (not 200) and raises the peppol/delivery_not_stored alert

#### Scenario: An upgrade moves the source trust into the consumer

- GIVEN an enabled source of a webhook's legacy type with a webhook secret
- WHEN the app is upgraded
- THEN one consumer of that webhook exists with that secret, scheme and header, and no account
- AND a second upgrade creates nothing
- @e2e exclude repair step: covered by PHPUnit and the live upgrade

#### Scenario: One consumer per webhook

@e2e tests/e2e/consumer-webhook-single.spec.ts
- GIVEN a `peppol-webhook` consumer
- WHEN an administrator saves a second `peppol-webhook` consumer
- THEN the save is refused with an error saying only one Peppol connection is allowed
- @e2e tests/e2e/consumer-webhook-single.spec.ts

### Requirement: An administrator chooses each webhook's account (REQ-CM-021)

The integriq admin settings MUST list every webhook in `WebhookProfiles`, with whether it is configured, whether a secret is set and its account's state, and MUST never return a secret. An administrator MUST be able to save a webhook's scheme, secret, header and account. A blank secret MUST keep the stored one. An account that does not exist, is disabled or lacks the webhook's rights on its schema MUST be refused with a field error. An administrator account MUST save with a warning.

#### Scenario: The settings list every webhook without its secret

@e2e tests/e2e/webhook-connections-secret.spec.ts
- GIVEN webhook consumers with secrets
- WHEN an administrator opens the webhook connections section
- THEN every webhook is listed with its account state
- AND no secret appears in the response
- @e2e tests/e2e/webhook-connections-secret.spec.ts

#### Scenario: An administrator chooses a webhook's account

- GIVEN a webhook consumer without an account
- WHEN an administrator chooses an account that may write the webhook's schema and saves
- THEN the consumer names that account and keeps its secret
- @e2e tests/e2e/webhook-connections-account.spec.ts

#### Scenario: An account that cannot write is refused

- GIVEN a webhook whose schema the account may not create in
- WHEN an administrator chooses that account
- THEN the save is refused with a field error naming the missing right
- @e2e exclude covered by `tests/Unit/Controller/WebhookConnectionsSettingsControllerTest.php::testUnusableAccountsAreRefused` (phpunit); backend behaviour with no browser surface

### Requirement: A consumer can authenticate by Open Formulieren webhook signature (REQ-CON-OF-001)

A `consumer` with `authorizationType` `open-formulieren` MUST authenticate a call by verifying the signature header named in its `authorizationConfiguration` over the raw request body, with the scheme, secret and tolerance stored there. Its `userId` MUST be the Nextcloud account the call acts as. An instance MUST hold at most one `open-formulieren` consumer. One `dso-stam` and one `open-formulieren` consumer MAY exist side by side.

#### Scenario: A valid Open Formulieren signature resolves to the consumer's account

- GIVEN an `open-formulieren` consumer with secret S and `userId` `of-intake`
- WHEN a call arrives with a valid timestamped HMAC signature over its raw body under S
- THEN authentication succeeds and resolves to the user `of-intake`
- @e2e exclude covered by `tests/Unit/Controller/OpenFormulierenConnectionIntakeTest.php::testASignedSubmissionCreatesItsCaseAsTheConnectionAccount` (phpunit); an inbound call with a valid timestamped HMAC X-OpenFormulieren-Signature and no login is authenticated and its case is created as the consumer's account of-intake (201, uid of-intake); ::testABadSignatureAnswers401AndWritesNothing is the refused control

#### Scenario: A second open-formulieren consumer is refused

- GIVEN an `open-formulieren` consumer exists
- WHEN an administrator saves another consumer with `authorizationType` `open-formulieren`
- THEN the save is refused with an error saying only one Open Formulieren connection is allowed
- @e2e exclude covered by `tests/Unit/EventListener/DsoStamConsumerListenerTest.php::testASecondOpenFormulierenConsumerIsRefused` (phpunit); backend behaviour with no browser surface

### Requirement: A consumer can authenticate by DSO STAM signature (REQ-CON-DSO-001)

A `consumer` with `authorizationType` `dso-stam` MUST authenticate a call by verifying the `X-DSO-Signature` header over the raw request body against its `authorizationConfiguration`: an HMAC shared secret when `mode` is `hmac`, a PKIoverheid certificate chain when `mode` is `pkioverheid`. Its `userId` MUST be the Nextcloud account the call acts as. An instance MUST hold at most one `dso-stam` consumer. Its `authorizationConfiguration` MUST stay write-only, as every consumer's does.

@e2e exclude backend signature verification and identity resolution: covered by PHPUnit, no browser surface

#### Scenario: A valid signature resolves to the consumer's account
- **GIVEN** a `dso-stam` consumer in `hmac` mode with secret S and `userId` `dso-intake`
- **WHEN** a call arrives with a valid HMAC-SHA256 signature over its raw body under S
- **THEN** authentication succeeds and resolves to the user `dso-intake`
- @e2e exclude covered by `tests/Unit/Service/Dso/DsoConnectionTest.php::testValidSignatureResolvesToTheConsumersAccount` (phpunit); a body signed under the consumer's secret authenticates to the account dso-intake and writes nothing; `::testBadSignatureThrowsSignatureException` is the refused control

#### Scenario: A second dso-stam consumer is refused
- **GIVEN** a `dso-stam` consumer exists
- **WHEN** an administrator saves another consumer with `authorizationType` `dso-stam`
- **THEN** the save is refused with an error saying only one DSO connection is allowed
- @e2e exclude covered by `tests/Unit/EventListener/DsoStamConsumerListenerTest.php::testASecondDsoStamConsumerIsRefused` (phpunit); a second dso-stam consumer is stopped with dso_connection_exists and "Only one DSO connection"; `::testEditingTheExistingConsumerPasses` shows the existing one still saves

#### Scenario: The trust configuration is never returned
- **GIVEN** a `dso-stam` consumer with an HMAC secret
- **WHEN** any API reads the consumer
- **THEN** the response carries no `authorizationConfiguration` secret
- @e2e exclude covered by `tests/vitest/consumerDraft.spec.js::does not clobber the write-only flag on the credential` (vitest) and `tests/Unit/Service/Consumer/IntegriqConsumerSourceWriteOnlyTest.php::testAnApiKeyMatchesTheStoredCredentialTheListLeavesOut` (phpunit); the merged register keeps `authorizationConfiguration` writeOnly, so OpenRegister strips it from every read, and engine readers take the stored value unrendered

### Requirement: A consumer holds several credentials and no plaintext key (REQ-CRED-001)

Integriq MUST store a consumer's credentials as a list, each with an id, a label, a type, a creation date, an optional expiry and a last used date. An API key MUST be stored only as a keyed hash. Existing plaintext keys MUST be moved into the list by a repair step that removes the plaintext only after the hashed entry is saved.

#### Scenario: an upgrade keeps existing partners working
- GIVEN a consumer whose API key is stored in plaintext before the upgrade
- WHEN the repair step has run
- THEN the partner's calls with the same key still pass, and no read of the consumer returns the key
- @e2e exclude repair step; covered by PHPUnit and a Newman call

### Requirement: A new key is shown exactly once (REQ-CRED-002)

Integriq MUST generate API keys on the server. The key MUST be returned only in the response that creates it, and MUST NOT be readable through any later request.

#### Scenario: an administrator hands a new key to a partner
@e2e tests/e2e/consumer-credentials.spec.ts
- GIVEN an administrator on a consumer's page
- WHEN they choose generate key and give it a label
- THEN a dialog shows the key with a copy button and says it cannot be shown again, and after closing it the page shows only the label and the first six characters
- @e2e tests/e2e/consumer-credentials.spec.ts

### Requirement: A key can be replaced without downtime (REQ-CRED-003)

Integriq MUST accept every unrevoked, unexpired credential of a consumer. It MUST record when each credential was last used, and MUST let an administrator revoke one credential without touching the others.

#### Scenario: a partner moves to a new key
@e2e tests/e2e/consumer-credentials.spec.ts
- GIVEN a consumer with an old key and a new key
- WHEN the partner has switched to the new key and the administrator sees the old key was last used two days ago
- THEN the administrator revokes the old key, and calls with the new key keep passing
- @e2e tests/e2e/consumer-credentials.spec.ts

### Requirement: A consumer is limited to the endpoints and actions its scopes allow (REQ-TOKV-005)

Integriq MUST store a list of scopes on a consumer and MUST let an endpoint rule require scopes per HTTP method. When an endpoint requires scopes, a caller MUST hold all of them, from its token's `scope` claim or from its consumer's stored scopes, or receive 403 naming the missing scope. An endpoint without required scopes MUST behave as before.

#### Scenario: a read-only consumer cannot write
- GIVEN an endpoint that requires `zaken:write` on POST and a consumer with only `zaken:read`
- WHEN the consumer posts to it
- THEN the answer is 403 and names `zaken:write`, and a GET from the same consumer passes
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceRequiredScopesTest.php::testAReadOnlyConsumerCannotWrite` (phpunit); backend behaviour with no browser surface

#### Scenario: an administrator sees who a new requirement locks out
@e2e tests/e2e/endpoint-required-scopes.spec.ts
- GIVEN an administrator adding `zaken:write` to an endpoint's POST rule
- WHEN they open the save dialog
- THEN the dialog lists the consumers that call this endpoint and lack the scope
- @e2e tests/e2e/endpoint-required-scopes.spec.ts
