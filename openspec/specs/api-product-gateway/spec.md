# api-product-gateway Specification

## Purpose
TBD - created by archiving change api-product-gateway. Update Purpose after archive.
## Requirements
### Requirement: API Product groups Endpoints into a named, versioned bundle (REQ-APG-001)

The system MUST provide an `api_product` OpenRegister schema representing a
named bundle of existing `Endpoint`s at a specific `version`, with a
`productSlug` grouping multiple version-rows of the same logical product, a
`visibility` (`public`|`private`), a `status` (`active`|`deprecated`), and a
`tiers` map of named rate-limit/quota policies with a `defaultTier`. An
`api_product`'s `endpoints` array MUST reference existing `Endpoint` uuids;
creating or updating an `api_product` MUST NOT create, modify, or delete the
`Endpoint`s it references.

@e2e exclude backend schema definition — covered by PHPUnit, no browser UI

#### Scenario: an API Product groups multiple endpoints

- GIVEN three existing `Endpoint`s serving `/publications`, `/publications/{id}`, and `/publications/{id}/attachments`
- WHEN an administrator creates an `api_product` with `productSlug: "woo-publications"`, `version: "2.0.0"`, and those three endpoint uuids in `endpoints`
- THEN the `api_product` is persisted with all three endpoint uuids AND none of the three `Endpoint` objects are modified
- @e2e exclude partly covered by `tests/e2e/spec-coverage/api-product-gateway.spec.ts` (the detail-page test stores an endpoint's uuid in the product's `endpoints` and removes it again); no test yet groups three endpoints or asserts that the `Endpoint` objects are left unmodified

#### Scenario: a product version is independent of other versions of the same product

- GIVEN two `api_product` rows sharing `productSlug: "woo-publications"` — one `version: "1.0.0"`, one `version: "2.0.0"`
- WHEN the `1.0.0` row's `endpoints` array is edited
- THEN the `2.0.0` row's `endpoints` array is unaffected
- @e2e exclude each version is its own `api_product` object in OpenRegister, so editing one row's `endpoints` writes only that object; no integriq code joins versions, so there is nothing of integriq's own to test

### Requirement: API Products management UI (REQ-APG-002)

Integriq MUST provide an **API Products** section in its SPA where an
administrator can browse, create, edit, and delete API Products, pick which
existing Endpoints belong to a product, and define/edit its named tiers.

#### Scenario: API Products list page mounts and shows content

@e2e tests/e2e/spec-coverage/api-product-gateway.spec.ts
- GIVEN an authenticated admin visits the integriq app
- WHEN they navigate to the API Products section via the sidebar nav or direct URL `/apps/integriq/products`
- THEN the API Products index page renders inside the main content area with content visible
- @e2e tests/e2e/spec-coverage/api-product-gateway.spec.ts

#### Scenario: product detail page exposes an endpoint picker and tier editor

@e2e tests/e2e/spec-coverage/api-product-gateway.spec.ts
- GIVEN at least one `api_product` and at least one `Endpoint` exist
- WHEN the administrator opens the product's detail page
- THEN they can add/remove Endpoints from the product's `endpoints` array and add/edit named tiers with a `rateLimit`/`quota`/`requiresApproval` configuration
- @e2e tests/e2e/spec-coverage/api-product-gateway.spec.ts

### Requirement: Consumer subscribes to an API Product at a tier (REQ-APG-003)

The system MUST let a Consumer be subscribed to an `api_product` at one of
its named `tiers` via `POST /api/products/{productId}/subscriptions`,
creating an `api_product_subscription` referencing the product, the
consumer, and the chosen tier. The chosen tier MUST exist in the product's
`tiers` map; an unknown tier MUST be rejected with HTTP 400.


#### Scenario: subscribing to a tier that requires no approval activates immediately

- GIVEN an `api_product` with a `free` tier where `requiresApproval` is absent (falsy)
- WHEN a Consumer subscribes at the `free` tier
- THEN an `api_product_subscription` is created with `status: active` and HTTP 201 is returned
- @e2e exclude covered by `tests/Unit/Controller/ProductSubscriptionsControllerTest.php::testSubscribeToNoApprovalTierActivatesImmediately` (phpunit); backend behaviour with no browser surface

#### Scenario: subscribing to an unknown tier is rejected

- GIVEN an `api_product` whose `tiers` map contains only `free` and `gold`
- WHEN a subscription request names tier `platinum`
- THEN the response is HTTP 400 and no `api_product_subscription` is created
- @e2e exclude covered by `tests/Unit/Controller/ProductSubscriptionsControllerTest.php::testSubscribeToUnknownTierReturns400` (phpunit); 400 and saveObject() is never called

### Requirement: Subscription approval gate reuses the HITL ApprovalService (REQ-APG-004)

When the chosen tier's `requiresApproval` is `true`, subscribing MUST create
the `api_product_subscription` with `status: pending_approval`, create a
`pending` `approval_request` via `ApprovalService::suspendForSubscription()`
(no `FlowToken` snapshot — see design.md Decision 4), notify the configured
`approverGroup`, and return HTTP 202 with the subscription id and the
approval_request id. Approving the request MUST flip the subscription's
`status` to `active` and stamp `activatedAt`; rejecting it MUST flip it to
`rejected`. A subscription that is not `active` MUST NOT receive its tier's
rate-limit/quota policy (`REQ-APG-005`); requests from a consumer with no
`active` subscription to a product's endpoint MUST receive HTTP 403.


#### Scenario: a gold tier requiring approval creates a pending subscription

- GIVEN an `api_product` whose `gold` tier has `requiresApproval: true`
- WHEN a Consumer subscribes at the `gold` tier
- THEN an `api_product_subscription` is created with `status: pending_approval`, a `pending` `approval_request` is created, the configured `approverGroup` is notified, and HTTP 202 is returned
- @e2e exclude covered by `tests/Unit/Controller/ProductSubscriptionsControllerTest.php::testSubscribeToApprovalGatedTierReturns202Pending` and `tests/Unit/Service/ApprovalServiceSubscriptionTest.php::testSuspendForSubscriptionPersistsPendingWithSubscriptionIdAndNotifiesApprovers` (phpunit); subscribing at a requiresApproval gold tier answers 202 with status pending_approval and the approval id, suspendForSubscription() is called with the tier's approverGroup, saves a pending approval_request for the subscription and notifies each member of that group with approval_pending

#### Scenario: approving the request activates the subscription

- GIVEN a `pending_approval` subscription with its linked `pending` `approval_request`
- WHEN an authorized approver approves the request
- THEN the subscription's `status` becomes `active` with `activatedAt` set
- @e2e exclude covered by `tests/Unit/Controller/ProductSubscriptionsControllerTest.php::testApproveActivatesSubscription` (phpunit); backend behaviour with no browser surface

#### Scenario: a pending subscription grants no access

- GIVEN a Consumer with only a `pending_approval` subscription to a product
- WHEN that consumer calls one of the product's endpoints
- THEN the response is HTTP 403 and no rate-limit policy from that product is applied
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testAPendingSubscriptionIsRefusedWithoutATierPolicy` (phpunit); the subscription lookup asks only for status active, so a consumer with only a pending_approval subscription gets 403 and the rate limiter is never called

### Requirement: Per-tier rate-limit enforcement extends the inbound rate limiter (REQ-APG-005)

The system MUST, for a request to an `Endpoint` that belongs to an
`api_product`, resolve the caller's `active` subscription to that product
and enforce the subscription's tier `rateLimit`/`quota` via the existing
`InboundRateLimitService::enforce()` (unmodified — see design.md Decision 5),
keyed on `(consumer, product)` so product-tier counters never share a bucket
with the consumer's plain per-endpoint counters. A request exceeding the
tier's `rateLimit.requestsPerWindow` or `quota.limit` MUST receive HTTP 429
with the same `RateLimit-*`/`Retry-After` header contract as
`consumer-management` `REQ-CON-RL-003`. When the endpoint is not part of any
`api_product`, or the consumer has no `active` subscription to that product,
today's Consumer-level `rateLimit`/`quota` (`REQ-CON-RL-002`) applies
unchanged.


#### Scenario: over-tier request returns 429

- GIVEN an `active` subscription at the `free` tier (`rateLimit {requestsPerWindow: 2, windowSeconds: 60}`)
- WHEN the subscribed consumer makes 3 requests to the product's endpoint within the same window
- THEN the first 2 succeed and the 3rd receives HTTP 429 with `Retry-After`
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testOverTierRequestReturns429WithRetryAfter` (phpunit); backend behaviour with no browser surface

#### Scenario: product-tier counters are independent of the consumer's own rateLimit

- GIVEN a Consumer with its own `rateLimit {requestsPerWindow: 100, windowSeconds: 60}` AND an `active` subscription to a product's `free` tier `{requestsPerWindow: 2, windowSeconds: 60}`
- WHEN the consumer calls the product's endpoint 3 times in the window
- THEN the 3rd request receives HTTP 429 from the tier limit even though the consumer's own 100-request budget is far from exhausted
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testOverTierRequestReturns429WithRetryAfter` (phpunit); with a 1000-request consumer budget and a free tier of 2, the tier's limit is enforced under a product:<product>:consumer:<consumer> key and answers 429 with Retry-After

#### Scenario: a non-product endpoint is unaffected

- GIVEN an `Endpoint` that belongs to no `api_product`
- WHEN its consumer calls it repeatedly within its own `rateLimit`
- THEN enforcement follows `consumer-management` `REQ-CON-RL-002` exactly as before this change
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testNonProductEndpointUsesConsumerLevelPolicyUnchanged` (phpunit); an endpoint in no api_product enforces the consumer's own rateLimit under the plain consumer key

### Requirement: Deprecated product version carries Sunset and Deprecation headers (REQ-APG-006)

The system MUST, when an `api_product`'s `status` is `deprecated`, ensure
every response served through any of that product's `endpoints` carries a
`Deprecation: true` header and a `Sunset` header (RFC 8594, HTTP-date
format) reflecting the product's `sunsetDate`. An `api_product` with
`status: active` MUST NOT add either header.

@e2e exclude backend response headers — covered by Newman, not browser UI

#### Scenario: a deprecated product version's endpoint responses carry Sunset and Deprecation

- GIVEN an `api_product` with `status: deprecated` and `sunsetDate: "2026-10-01T00:00:00+00:00"`, grouping an endpoint `/publications`
- WHEN a request is served through `/publications`
- THEN the response carries `Deprecation: true` and `Sunset: Thu, 01 Oct 2026 00:00:00 GMT`
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testBuildDeprecationHeadersForDeprecatedProduct` (phpunit); response headers with no browser surface

#### Scenario: an active product version's endpoint responses carry neither header

- GIVEN an `api_product` with `status: active` grouping an endpoint `/publications`
- WHEN a request is served through `/publications`
- THEN the response carries neither `Deprecation` nor `Sunset`
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testBuildDeprecationHeadersEmptyForActiveProduct` (phpunit); response headers with no browser surface

#### Scenario: an endpoint shared by an active and a deprecated version reflects only the version it was dispatched through

- GIVEN `productSlug: "woo-publications"` has a `deprecated` `1.0.0` row and an `active` `2.0.0` row, each grouping its own endpoint set
- WHEN a request is served through the `1.0.0` row's endpoint
- THEN Deprecation/Sunset headers are present, regardless of `2.0.0`'s status
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testResolveProductForEndpointFindsContainingProduct` and `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testBuildDeprecationHeadersForDeprecatedProduct` (phpunit); the headers come from the product row that contains the dispatched endpoint, not from another version of the slug

### Requirement: Gateway analytics per API Product (REQ-APG-007)

The system MUST compute, per `api_product`, a request count, an error rate
(share of requests with `statusCode >= 400`), and p50/p95/p99 response-time
latency percentiles from inbound `call_log` rows carrying that product's
uuid (see `endpoint-runtime` `REQ-EP-009` for how those rows are produced),
and surface them both on the API Products detail page
(`GET /api/products/{productId}/analytics`) and as Prometheus gauges (see
`prometheus-metrics` `REQ-PROM-012`/`REQ-PROM-013`).

@e2e exclude backend analytics computation — covered by PHPUnit, no browser UI

#### Scenario: analytics reflect recent traffic

- GIVEN a product with 100 recorded inbound `call_log` rows in the last hour, 5 with `statusCode >= 400`
- WHEN `GET /api/products/{productId}/analytics` is called
- THEN `requestCount` is 100 and `errorRate` is 0.05
- @e2e exclude covered by `tests/Unit/Service/ProductUsageFiguresTest.php::testHundredRowsWithFiveErrorsGiveAnErrorRateOfFiveHundredths` (phpunit); the figures are computed server side

#### Scenario: latency percentiles are computed from responseTime

- GIVEN a product's recent inbound `call_log` rows with `responseTime` values ranging 10ms-500ms
- WHEN the analytics endpoint (or the Prometheus scrape) computes percentiles
- THEN `p50`/`p95`/`p99` reflect the 50th/95th/99th percentile of the recorded `responseTime` values
- @e2e exclude covered by `tests/Unit/Service/ProductUsageFiguresTest.php::testTheTotalsCountErrorsAndTakeNearestRankPercentiles` (phpunit); the figures are computed server side

#### Scenario: a product with no recorded traffic reports zero, not an error

- GIVEN a newly created product with no inbound `call_log` rows yet
- WHEN analytics are requested
- THEN `requestCount` is 0, `errorRate` is 0, and latency percentiles are 0 — no error is raised
- @e2e exclude covered by `tests/Unit/Service/ProductUsageFiguresTest.php::testNoRowsAreZero` (phpunit); the figures are computed server side

### Requirement: An API product can declare event channels (REQ-AAPI-001)

The `api_product` schema MUST accept a `channels` array whose items carry a
`slug`, a `title`, a non-empty list of CloudEvent `types` and a `description`.
A channel slug MUST be unique within a product version. The API product detail
page MUST let an administrator add, edit and remove channels.

#### Scenario: an administrator adds a publications channel
@e2e tests/e2e/events-async-api-products.spec.ts
- GIVEN an administrator on the detail page of the product `woo-publications` version 2.0.0
- WHEN they add a channel `publications` carrying `nl.woo.publication.created` and save
- THEN the product's channels section lists `publications` with its type
- @e2e tests/e2e/events-async-api-products.spec.ts

### Requirement: A consumer reaches a channel under the product's policies (REQ-AAPI-002)

Pulling a channel's events through `GET /api/products/{productSlug}/channels/{channel}/events`
and registering a push subscription through
`POST /api/products/{productSlug}/channels/{channel}/subscriptions` MUST
authenticate the consumer the way a product endpoint does, MUST answer 403
`subscription_required` when the consumer has no active subscription to that
product, and MUST enforce the subscription tier's rate limit and quota under
the same counter key the product's endpoints use. A deprecated product version
MUST add the same Deprecation and Sunset headers to a pull response as to an
endpoint response.

#### Scenario: no subscription, no events
- GIVEN a consumer with a valid API key and no subscription to `woo-publications`
- WHEN it pulls the `publications` channel
- THEN the response is 403 with error `subscription_required`
- @e2e exclude covered by `tests/Unit/Controller/ProductChannelsControllerChannelTest.php::testNoSubscriptionNoEvents` (phpunit); backend behaviour with no browser surface

#### Scenario: endpoints and channels share one tier budget
- GIVEN a consumer on the `free` tier with 2 requests per 60 seconds
- WHEN it calls a product endpoint once and pulls a product channel twice within the window
- THEN the third request receives 429 with `Retry-After`
- @e2e exclude a rate-limit counter; covered by PHPUnit on ProductPolicyService

#### Scenario: endpoint enforcement is unchanged
- GIVEN the existing tests for REQ-APG-004 and REQ-APG-005
- WHEN they run against the moved policy code
- THEN they pass without modification
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceMcpTargetTest.php::testAnApiEndpointIsUnchanged` (phpunit); backend behaviour with no browser surface

### Requirement: Push deliveries follow the product subscription (REQ-AAPI-003)

A push subscription created through a channel MUST filter on the channel's
CloudEvent types, MUST be signed like any webhook subscription, and MUST name
the product subscription it rides on. Each push delivery MUST count against
the tier quota. A delivery over quota MUST be deferred to the end of the quota
window and MUST NOT be dropped. When the product subscription is revoked,
integriq MUST stop push deliveries for that consumer. The route MUST refuse a
sink that is not `https` or that resolves to a loopback, link-local, private or
metadata address.

#### Scenario: a revoked consumer stops receiving
- GIVEN a consumer with a push subscription on `publications`
- WHEN an administrator revokes its product subscription and a publication is created
- THEN no delivery is made to the consumer's sink
- @e2e exclude covered by `tests/Unit/Service/EventServiceProductHoldTest.php::testARevokedConsumerStopsReceiving` (phpunit); backend behaviour with no browser surface

#### Scenario: over quota waits
- GIVEN a consumer whose tier quota for the day is spent
- WHEN a matching event is dispatched to its push subscription
- THEN the delivery is recorded as failed with `retryAfter` at the end of the quota window and is delivered after it
- @e2e exclude covered by `tests/Unit/Service/EventServiceProductHoldTest.php::testOverQuotaWaitsWithoutSpendingARetry` (phpunit); a spent tier quota records the delivery as failed with retryAfter at the window's end and nextAttempt set there, so the retry delivers it after the window; backend behaviour with no browser surface

#### Scenario: an internal sink is refused
- GIVEN a consumer registering a push subscription with sink `http://169.254.169.254/latest`
- WHEN it posts the registration
- THEN the response is 400 and no subscription is created
- @e2e exclude covered by `tests/Unit/Controller/ProductChannelsControllerChannelTest.php::testAnInternalSinkIsRefused` (phpunit); backend behaviour with no browser surface

### Requirement: The product publishes an AsyncAPI document of its channels (REQ-AAPI-004)

`GET /api/products/{productSlug}/asyncapi.json` MUST return an AsyncAPI 3.0
document generated from the latest active version of the product, with one
channel per product channel, one message per CloudEvent type, and the pull and
push operations. The document MUST be readable without authentication when the
product's visibility is `public`, and MUST require an authenticated consumer
with an active subscription when it is `private`.

#### Scenario: a developer reads the channels of a public product
- GIVEN the public product `woo-publications` with channel `publications`
- WHEN a developer requests its AsyncAPI document
- THEN the document is valid AsyncAPI 3.0 and lists channel `publications` with message `nl.woo.publication.created`
- @e2e exclude covered by `tests/Unit/Service/AsyncApiDocumentSchemaTest.php::testAProductWithChannelsIsAValidAsyncApiDocument` (phpunit); the document built for woo-publications 2.0.0 validates against the AsyncAPI 3.0.0 schema and channel `publications` references message `nl.woo.publication.created`, which components.messages defines

### Requirement: Product usage is split per consumer and per endpoint (REQ-APGU-001)

The analytics of an API product MUST give, besides the product total, one entry
per consumer and one entry per endpoint that had traffic in the period. Each
entry MUST carry the request count, the error rate and the p50, p95 and p99
response times, computed the same way as the product total of REQ-APG-007. The
entries MUST be sorted by request count, highest first. A consumer or endpoint
without traffic in the period MUST NOT appear. The analytics MUST stay readable
by administrators only.

#### Scenario: an administrator sees which partner causes the errors
@e2e tests/e2e/api-product-usage.spec.ts
- GIVEN an API product with two consumers, where one consumer's calls fail one time in five and the other's never fail
- WHEN an administrator opens the product's usage
- THEN the consumer list shows both consumers with their own request count and error rate
- AND the product total equals the sum of the consumer entries
- @e2e tests/e2e/api-product-usage.spec.ts

#### Scenario: an administrator sees which endpoint is slow
@e2e tests/e2e/api-product-usage.spec.ts
- GIVEN an API product with three endpoints, of which one answers in two seconds and two answer within a hundred milliseconds
- WHEN an administrator opens the product's usage
- THEN the endpoint list shows the slow endpoint with its own p95 response time
- @e2e tests/e2e/api-product-usage.spec.ts

#### Scenario: a subscriber cannot read another subscriber's figures
@e2e tests/e2e/api-product-usage.spec.ts
- GIVEN a user who is not an administrator
- WHEN they ask for a product's analytics
- THEN the request is refused and no consumer entry is returned
- @e2e tests/e2e/api-product-usage.spec.ts

### Requirement: A developer finds the published API products (REQ-DEVP-001)

Integriq MUST offer a portal page to members of the configured developer group. It MUST list every product whose visibility is public, with its description, versions, tiers and published OpenAPI description, and MUST NOT list a private product.

#### Scenario: a developer browses the portal
@e2e tests/e2e/developer-portal.spec.ts
- GIVEN a developer in the group `integriq-developers`
- WHEN they open the developer portal
- THEN they see the public product "Zaken API" with its tiers and documentation, and no private product
- @e2e tests/e2e/developer-portal.spec.ts

### Requirement: A developer requests access for their own application (REQ-DEVP-002)

Integriq MUST let a developer create an application, which is a consumer they own, and request access to a product and tier for it. The request MUST open the product's existing approval. Every portal action MUST refuse a consumer the developer does not own and write nothing.

#### Scenario: a request waits for the approver
@e2e tests/e2e/developer-portal.spec.ts
- GIVEN a developer with an application
- WHEN they request access to "Zaken API" on the basic tier
- THEN a subscription is pending approval, and the product's approver group sees the request
- @e2e tests/e2e/developer-portal.spec.ts

#### Scenario: another developer's application is out of reach
@e2e tests/e2e/developer-portal.spec.ts
- GIVEN developer A and developer B's application
- WHEN A requests access using B's application id
- THEN the answer is 404 and no subscription is written
- @e2e tests/e2e/developer-portal.spec.ts

### Requirement: A developer manages the keys of their own application (REQ-DEVP-003)

Integriq MUST let a developer generate, list and revoke the keys of an application they own, with each new key shown once, without an administrator.

#### Scenario: a developer replaces a leaked key
@e2e tests/e2e/developer-portal.spec.ts
- GIVEN a developer whose key leaked
- WHEN they generate a new key in the portal, switch their system to it and revoke the old one
- THEN calls with the new key pass and calls with the old key get 401
- @e2e tests/e2e/developer-portal.spec.ts

### Requirement: Subscribers are told when a product they use changes (REQ-DEVP-004)

When an administrator deprecates a product, sets or moves its sunset date, publishes a new version or retires it, integriq MUST write one change notice per active subscription and MUST notify the subscription's owner by Nextcloud notification and mail. A retired product MUST answer 410 to its subscribers.

#### Scenario: a deprecation reaches the developer before the sunset
@e2e tests/e2e/product-change-notice.spec.ts
- GIVEN "Besluiten API" with an active subscription owned by a developer
- WHEN an administrator marks it deprecated with sunset date 2027-01-01
- THEN the developer gets a notification naming the product and the date, and the product page lists the notice as sent
- @e2e tests/e2e/product-change-notice.spec.ts

### Requirement: A subscription can end on a date (REQ-DEVP-005)

Integriq MUST let an administrator set an end date on a subscription. After that date calls through the subscription MUST be refused with 403 naming the date. Integriq MUST remind the owner fourteen days before, and MUST mark the subscription expired.

#### Scenario: a pilot subscription stops on its end date
- GIVEN a subscription ending 2026-12-31
- WHEN its consumer calls on 2027-01-02
- THEN the answer is 403 and names 2026-12-31, and the subscription shows as expired
- @e2e exclude covered by `tests/Unit/Service/EndpointServiceTierPolicyTest.php::testAnEndedSubscriptionIsRefusedNamingItsEndDate` (phpunit); backend behaviour with no browser surface
