---
status: done
---

# live-payment-providers Specification

## Purpose

Integriq connects to a live payment service provider (PSP) so sibling
apps can create a payment, present a checkout URL, and reliably learn the
outcome — without embedding a PSP client of their own. It is delivered in the
same family as `peppol-access-point-connector` and
`psd2-ais-bank-feed-connector`: a provider abstraction (interface + sandbox
`log` binding + a real REST binding), PSP credentials resolved through the
OpenRegister credential broker (ADR-007), and integration via CloudEvents
(`events-cloudevents`) and the integriq HMAC webhook-signature pattern
(`webhook-signing`) — not a parallel framework. Mollie is the first real
binding (dominant NL PSP; iDEAL the dominant NL method).

Two controls are load-bearing because this moves money. First, the inbound
webhook is signature-gated: an unauthenticated payment-status webhook would
let anyone who learns a payment id fabricate a "paid" event. Second, the
webhook body's status claim is never trusted — a real Mollie webhook is
unauthenticated and carries only an `id`, so the connector treats the POST as
a bare trigger and always re-derives the authoritative status from the
provider. Replay is guarded by `payment_intent.lastOutcome` so a redelivered
webhook cannot double-reconcile.

Per ADR-022 the PSP integration lives here; leaf apps (e.g. shillinq) consume
it via its REST surface and its `nl.conduction.payment.status` CloudEvent,
whose payload is shaped identically to `PaymentReconciliationService::
reconcile()`'s `$event` parameter.


**OpenSpec changes**
- `live-payment-providers` (done) — introduces the `payment_intent` schema,
  the `PaymentProviderInterface` abstraction (`log`/sandbox + Mollie REST
  bindings), the `POST /api/payments` creation endpoint, the signature-gated
  `POST /api/payments/webhook` that always re-derives status via
  `fetchPaymentStatus()` rather than trusting the body, status mapping to
  `authorized|captured|failed|voided` with `nl.conduction.payment.status`
  CloudEvent emission, and the `lastOutcome` idempotency guard against
  replayed webhooks. Archived at
  `openspec/changes/archive/2026-07-13-live-payment-providers/`.

## Requirements
### Requirement: Payment creation endpoint accepting shillinq's payload contract (REQ-LPP-001)

Integriq MUST expose `POST /api/payments` that creates a payment against
the configured PSP source and returns a checkout URL. The request body MUST
accept exactly the envelope shillinq's `MolliePaymentAdapterInterface::
createPayment()` already documents: `amount{value, currency}`, `description`,
`redirectUrl`, `webhookUrl`, an optional `method` (`ideal` is the default/
primary method; `creditcard`, `bancontact`, `sepadirectdebit` MUST also be
accepted as passthrough), and `metadata` (opaque object, e.g.
`invoiceId`/`depositPaymentId`, `administrationId`, `correlationId`). A
request missing `amount.value`, `amount.currency`, or `description` MUST
return HTTP 400, never a 500. When the PSP is unreachable or errors the
endpoint MUST return HTTP 502 with a descriptive, secret-free error, never a
crash. The endpoint requires an authenticated Nextcloud session
(`#[NoAdminRequired]`) — it is not public.

#### Scenario: a valid request returns a checkout URL
@e2e exclude an HTTP contract (POST /api/payments returns checkoutUrl and providerPaymentId) with no screen of its own; the API check is Newman's job

- GIVEN a payment source and a request with `amount.value="10.00"`,
  `amount.currency="EUR"`, `description`, `redirectUrl`, `webhookUrl`,
  `method="ideal"`
- WHEN `POST /api/payments` is called
- THEN the response SHALL be HTTP 200 with a non-empty `checkoutUrl` and a
  provider-assigned `providerPaymentId`
  browser UI

#### Scenario: a request missing a required amount field is rejected with 400
@e2e exclude an HTTP contract (400 on POST /api/payments without amount.currency) with no screen of its own; the API check is Newman's job

- GIVEN a request for `POST /api/payments` with no `amount.currency`
- WHEN the endpoint runs
- THEN the response SHALL be HTTP 400 with a descriptive error, not a 500

#### Scenario: an unreachable provider returns a descriptive 502
@e2e exclude an HTTP contract (502 with a secret-free error on POST /api/payments when the PSP is unreachable) with no screen of its own; the API check is Newman's job

- GIVEN a `mollie` payment source whose configured endpoint is unreachable
- WHEN `POST /api/payments` is called
- THEN the response SHALL be HTTP 502 with a secret-free descriptive error

### Requirement: Payment-provider abstraction with log and Mollie bindings (REQ-LPP-002)

The connector MUST define a `PaymentProviderInterface`
(`lib/Service/Payment/`) with at minimum `createPayment(sourceConfiguration,
payload)` and `fetchPaymentStatus(sourceConfiguration, providerPaymentId)`. A
source's `configuration.provider` selects the binding:

- `log` — `LogPaymentProvider`, a sandbox binding that performs no real
  network call, returns a synthetic `MOCK-PAY-<n>` payment id and a
  deterministic canned checkout URL from `createPayment`, and returns a
  caller-seeded status from `fetchPaymentStatus` with no upstream call. It
  MUST NOT read any secret. It is the default for dev/CI and every test in
  this change MUST exercise it (no network).
- `mollie` — `MolliePaymentProvider`, a Mollie Payments API v2 binding driven
  by `configuration.baseUrl` (defaults to `https://api.mollie.com/v2`) and
  `authentication.credentialRef`; every outbound call MUST go through the
  credential broker (`BrokeredCallService`) so the Mollie API key is injected
  at call time and never stored in the source config.

The interface MUST be the single seam through which payment creation and
status lookup occur, and MUST be designed so a second method or provider
(e.g. a future Wero binding — iDEAL retires end-2027) can be added without
changing the interface signature.

#### Scenario: the log provider creates a payment without a network call or secret
@e2e exclude a sandbox-provider rule (LogPaymentProvider returns MOCK-PAY-<n> and a canned checkout URL with no outbound HTTP call or credential read) with no screen of its own; asserted by PHPUnit

- GIVEN a payment source with `configuration.provider: log`
- WHEN a payment is created
- THEN a synthetic `MOCK-PAY-<n>` provider payment id and a canned checkout
  URL SHALL be returned with no outbound HTTP call and no credential read

#### Scenario: the Mollie provider brokers its API key
@e2e exclude an outbound call property (the Mollie API key injected by the credential broker at call time) observable only at an external system; asserted by PHPUnit on MolliePaymentProvider

- GIVEN a payment source with `configuration.provider: mollie` and
  `authentication.credentialRef`
- WHEN a payment is created or a status is fetched
- THEN the outbound call SHALL be dispatched through the credential broker
  with the Mollie API key injected at call time
- AND the API key SHALL NOT appear in the source configuration, exports, or
  logs

### Requirement: Signature-gated webhook that never trusts an inbound status claim (REQ-LPP-003)

The connector MUST expose `POST /api/payments/webhook`, a `#[PublicPage]`
`#[NoCSRFRequired]` endpoint gated by the source's `configuration.
webhookSignature` (`{scheme, secret, header, toleranceSeconds}`), verified via
the same HMAC scheme (constant-time compare, timestamp tolerance) as
`peppol-access-point-connector`'s inbound webhook. A missing or invalid
signature MUST return HTTP 401 before any provider call, state change, or
event emission. Once verified, the endpoint MUST treat the inbound body as a
bare trigger only — it MUST NOT trust any status field supplied in the body —
and MUST always re-derive the authoritative status by calling
`PaymentProviderInterface::fetchPaymentStatus()` against the configured
provider before doing anything else.

#### Scenario: an unsigned or tampered callback is rejected before any side effect
@e2e exclude an HTTP contract (401 on an unsigned or tampered POST /api/payments/webhook) with no screen of its own; the API check is Newman's job

- GIVEN an inbound callback whose signature is missing or does not verify
- WHEN it arrives at `POST /api/payments/webhook`
- THEN the response SHALL be HTTP 401
- AND no payment_intent SHALL change state and no event SHALL be emitted

#### Scenario: a verified callback ignores any status claim in the body
@e2e exclude a provider webhook (a status claim in the POST /api/payments/webhook body is ignored in favour of fetchPaymentStatus) from an external system; asserted by PHPUnit

- GIVEN a verified webhook body that (incorrectly) claims `"status": "paid"`
  for a payment id whose true provider status is `open`
- WHEN the webhook is processed
- THEN the connector SHALL call `fetchPaymentStatus()` and use ITS answer
  (`open`) — the body's claimed status SHALL have no effect
  PHPUnit

### Requirement: Status mapping to shillinq's outcome vocabulary and CloudEvent emission (REQ-LPP-004)

On a verified webhook call (REQ-LPP-003), the connector MUST map the
provider-native status returned by `fetchPaymentStatus()` onto the outcome
vocabulary `PaymentReconciliationService` already defines
(`authorized|captured|failed|voided`), using at minimum: Mollie
`paid`→`captured`, `authorized`→`authorized`, `failed`|`expired`→`failed`,
`canceled`→`voided`. Statuses with no mapped outcome (`open`, `pending`)
MUST be treated as a no-op (no event). On an actual mapped-outcome change the
connector MUST emit exactly one `nl.conduction.payment.status` CloudEvent via
`EventService::emitCloudEvent()`, with a payload shaped identically to
`PaymentReconciliationService::reconcile()`'s `$event` parameter:
`{paymentIntentId, outcome, errorCode, errorMessage, settlementReference,
gatewayFeeAmount}`, where `paymentIntentId` carries the *provider* payment id
(the same value `PaymentReconciliationService` resolves records by).

#### Scenario: a captured payment emits a status event shillinq's reconciliation can consume
@e2e exclude a provider webhook (re-fetched status paid on POST /api/payments/webhook emits nl.conduction.payment.status with outcome captured) from an external system; asserted by PHPUnit

- GIVEN a `payment_intent` created via the log provider and a verified
  webhook call whose re-fetched status is `paid`
- WHEN the webhook is processed
- THEN one `nl.conduction.payment.status` CloudEvent SHALL be emitted with
  `outcome="captured"` and `paymentIntentId` equal to the provider payment id

#### Scenario: an unmapped status is a no-op
@e2e exclude a provider webhook (re-fetched status open on POST /api/payments/webhook is a no-op) from an external system; asserted by PHPUnit

- GIVEN a verified webhook call whose re-fetched status is `open`
- WHEN the webhook is processed
- THEN no `payment_intent` state change and no CloudEvent SHALL occur

### Requirement: Idempotency on payment id — a replayed webhook must not double-reconcile (REQ-LPP-005)

The connector MUST track the last-emitted outcome per `payment_intent`
(`lastOutcome`). A webhook call whose re-fetched status maps to the SAME
outcome already recorded MUST be a no-op: no second CloudEvent SHALL be
emitted, and the response MUST still be `{"received": true}` (HTTP 200) so
the provider stops retrying.

#### Scenario: a replayed webhook for an already-captured payment does not double-reconcile
@e2e exclude a provider webhook (a replayed signed POST /api/payments/webhook with the same lastOutcome emits no second event and answers 200) from an external system; asserted by PHPUnit

- GIVEN a `payment_intent` whose `lastOutcome` is already `captured`
- WHEN a second, correctly signed webhook call re-fetches status `paid`
  (mapping to `captured` again)
- THEN no second `nl.conduction.payment.status` CloudEvent SHALL be emitted
- AND the response SHALL still be HTTP 200 `{"received": true}`

### Requirement: Payment-provider credentials brokered, never plaintext (REQ-LPP-006)

The Mollie API key MUST be resolved through the OpenRegister credential
broker via `authentication.credentialRef` and MUST NOT be stored as plaintext
in source configuration, exports, logs, or error messages (ADR-007). When
required key material cannot be supplied for the `mollie` provider, the
connector MUST fail closed with an actionable configuration error and MUST
NOT fall back to a plaintext key. The `log` provider needs no secret and MUST
remain usable with none configured.

#### Scenario: the Mollie key is brokered and never appears in config or logs
@e2e exclude a security property (the Mollie key brokered and absent from source config, exports, logs and errors) not observable in a page; asserted by PHPUnit

- GIVEN a `mollie` payment source configured with
  `authentication.credentialRef`
- WHEN a payment is created or its status is fetched
- THEN the Mollie key SHALL be resolved through the credential broker
- AND the key SHALL NOT appear in source config, exports, logs, or errors

#### Scenario: absent key material fails closed with no plaintext fallback
@e2e exclude a security property (no plaintext-key fallback when a mollie credentialRef cannot supply the key) not observable in a page; asserted by PHPUnit

- GIVEN a `mollie` payment source whose `credentialRef` cannot supply the key
- WHEN a payment creation is attempted
- THEN it SHALL fail with an actionable config error (e.g.
  `YOUR_API_KEY_HERE` placeholder text in documentation only, never a
  fallback value used at runtime)
- AND no plaintext-key fallback SHALL be used

### Requirement: An administrator reviews payments on the payments page (REQ-PRV-001)

Integriq MUST offer a "Payments" page listing every `payment_intent` with
its created date, description, amount and currency, provider, provider
status, last outcome and source. The page MUST filter by provider status and
by source, and MUST show every property of one payment in its detail view.
The page MUST NOT offer create or edit.

#### Scenario: a paid school fee shows as captured
@e2e tests/e2e/payments-review.spec.ts
- GIVEN a payment created through `POST /api/payments` that the provider reports as paid
- WHEN an administrator opens "Payments"
- THEN the payment is listed with status `paid`, last outcome `captured` and its source
- e2e: `tests/e2e/payments-review.spec.ts`

#### Scenario: an administrator narrows the list to open payments
@e2e tests/e2e/payments-review.spec.ts
- GIVEN payments in the states `open`, `paid` and `expired`
- WHEN the administrator filters on `open`
- THEN only the open payment is listed
- e2e: `tests/e2e/payments-review.spec.ts`

### Requirement: A payment's status is refreshed from the provider on request (REQ-PRV-002)

A principal holding the `payments.review` action MUST be able to refresh one
payment's status. The refresh MUST re-derive the status from the provider
through the same path as the signed webhook, MUST apply the `lastOutcome`
guard, and MUST emit `nl.conduction.payment.status` only when the outcome
changed.

#### Scenario: a payment behind a firewall is settled by hand
@e2e tests/e2e/payments-review.spec.ts
- GIVEN a payment the provider marked paid whose webhook never reached the instance
- WHEN an administrator chooses "Refresh status" on it
- THEN its status becomes `paid`, its last outcome `captured`, and one status event is emitted
- e2e: `tests/e2e/payments-review.spec.ts`

#### Scenario: a second refresh changes nothing
- GIVEN a payment whose last outcome is already `captured`
- WHEN it is refreshed again
- THEN no second status event is emitted
- @e2e exclude covered by `tests/Unit/Service/PaymentIntentServiceReviewTest.php::testASecondRefreshEmitsNothing` (phpunit); refreshing a payment whose lastOutcome is already captured answers noop and emits no CloudEvent

#### Scenario: a user without the review action cannot refresh
@e2e exclude an HTTP contract (POST /api/payments/{id}/refresh refused without payments.review, no provider call) with no screen of its own; the API check is Newman's job
- GIVEN a signed-in user who does not hold `payments.review`
- WHEN they post to `/api/payments/{id}/refresh`
- THEN the request is refused and no provider call is made

### Requirement: A payment source moves to a live provider with a checked key (REQ-PRV-003)

The source form MUST show a payment provider step for a source of type
`payment`. The provider MUST be picked from the bindings
`GET /api/payments/providers` returns, and the key MUST be picked from the
credential broker. "Check provider" MUST call the binding's read-only probe
and report whether the key is accepted and whether it is a `test` or a
`live` key. The key MUST NOT appear in the response, the form or the logs.

#### Scenario: an administrator activates Mollie in test mode
@e2e tests/e2e/payments-review.spec.ts
- GIVEN the seeded "iDEAL ouderbijdrage" source on the log provider
- WHEN an administrator picks Mollie, picks a brokered key and chooses "Check provider"
- THEN the form reports the key accepted in `test` mode, and after saving, a new payment returns a Mollie checkout URL
- e2e: `tests/e2e/payments-review.spec.ts`

#### Scenario: a refused key is reported before going live
- GIVEN a brokered key Mollie does not accept
- WHEN the administrator chooses "Check provider"
- THEN the form reports the refusal, and the key value is not shown
- @e2e exclude covered by `tests/vitest/paymentsReview.spec.js::reports a refused key with the reason` (vitest) and `tests/Unit/Service/PaymentIntentServiceReviewTest.php::testCheckProviderPinsTheTargetAndPassesOnlyTheCredentialRef` (phpunit); "Check provider" on a key Mollie refuses renders 'The provider refused: <reason>', the draft sent carries only the broker credentialRef and neither it nor the answer shows a key value

### Requirement: An unknown provider value is refused, not run as the stub (REQ-PRV-004)

When a payment source names a provider integriq has no binding for, payment
creation and status refresh MUST fail with an error naming the value. A
source with no provider value MUST keep running on `log`.

#### Scenario: a mistyped provider stops a payment instead of faking it
- GIVEN a payment source whose provider is `Mollie` with a capital letter
- WHEN a sibling app posts to `/api/payments`
- THEN the response is a provider error naming `Mollie`, and no `payment_intent` is stored
- @e2e exclude a server-to-server call with no screen; covered by PHPUnit on PaymentIntentService

### Requirement: A payment is readable only by administrators and its owner (REQ-PRV-005)

The `payment_intent` schema MUST carry an `authorization` block that denies
read, create, update, delete and destroy to every group, leaving the
administrator and object owner bypasses in place.

#### Scenario: a colleague cannot read a payment
@e2e exclude an authorisation rule (the payment_intent authorization block hides payments from a non-admin non-owner listing through OpenRegister) with no screen of its own; asserted by PHPUnit
- GIVEN a signed-in user who is not an administrator and did not create the payment
- WHEN they list `payment_intent` objects through OpenRegister
- THEN no payment is returned

### Requirement: A log-provider payment is settled on the sandbox checkout (REQ-LPP-010)

The log provider MUST give each payment a checkout address on integriq's own sandbox checkout route and a provider payment id with a random part that cannot be derived from earlier ids. Opening that checkout for a payment whose provider is `log` MUST settle it as `paid` through the same status path a verified webhook takes, so the `lastOutcome` guard applies and at most one `captured` status event is emitted, and MUST then redirect the payer to the payment's return address (an absolute http(s) address), or to the instance root when it has none. A payment on any other provider, or an id integriq does not know, MUST NOT be settled and MUST answer 404.

#### Scenario: The payer returns from the sandbox checkout as paid
- GIVEN an open payment of EUR 25.00 created on a `log` source with return address `https://portal.example/done`
- WHEN the payer opens its checkout address
- THEN the payment is stored with status `paid` and outcome `captured`
- AND one `nl.conduction.payment.status` event with outcome `captured` is emitted
- AND the payer is redirected to `https://portal.example/done`
- @e2e exclude covered by `tests/Unit/Service/Payment/SandboxPaymentSettlerTest.php::testAnOpenLogPaymentIsSettledAsPaid` (phpunit); settle stores paid/captured, emits one captured status event and answers the return address, without asking the provider

#### Scenario: A second visit changes nothing
- GIVEN a log-provider payment already settled through its checkout
- WHEN the checkout is opened again
- THEN no second status event is emitted and the payer is redirected again
- @e2e exclude covered by `tests/Unit/Service/Payment/SandboxPaymentSettlerTest.php::testASecondVisitEmitsNoSecondEvent` (phpunit); a settled payment answers noop with no status event and the same return address

#### Scenario: A live payment is never settled by the sandbox checkout
@e2e exclude an HTTP contract (404 on the sandbox checkout route for a mollie payment, which stays unchanged) with no screen of its own; the API check is Newman's job
- GIVEN a payment created on a `mollie` source
- WHEN someone opens the sandbox checkout route with its provider payment id
- THEN the payment is unchanged and the answer is 404

### Requirement: A sibling app submits a payment batch through a typed command (REQ-LPP-011)

Integriq MUST answer a `PaymentBatchRequestedEvent` by submitting the batch's credit transfers to the binding of the resolved payment source, and MUST write the provider's batch id and one result per submitted line (`lineRef`, `providerPaymentId`, `status` `accepted` or `refused`, `reason`) into the event's result slot, in the order submitted. A binding without a batch method MUST be refused with code `unsupported`, an invalid batch with `invalid`, a missing source with `no-source` and a provider failure with `provider-error`; nothing MUST be thrown to the caller. A refused line MUST NOT refuse the batch. The `log` binding MUST make no network call and read no secret.

#### Scenario: A batch on the log sandbox is accepted line by line
@e2e exclude a typed command (PaymentBatchRequestedEvent on the log provider returns a batch id and accepted lines) with no screen of its own; asserted by PHPUnit
- GIVEN a payment source on the `log` provider
- WHEN shillinq dispatches a batch of two lines with valid IBANs
- THEN the result holds a provider batch id, `dormant` true and two accepted lines, each with a provider payment id

#### Scenario: A refused line is named and the rest stay accepted
@e2e exclude a pure data rule (a batch line with a failing IBAN is refused with its reason while the rest stay accepted) with no screen of its own; asserted by PHPUnit
- GIVEN the same batch where one line's IBAN fails the check
- WHEN it is submitted
- THEN that line is `refused` with the reason and no provider payment id, and the other line is `accepted`

#### Scenario: A binding without outgoing transfers refuses the batch
@e2e exclude a typed command (PaymentBatchRequestedEvent on a mollie source answers refusal code unsupported) with no screen of its own; asserted by PHPUnit
- GIVEN a payment source on the `mollie` provider
- WHEN a batch is dispatched
- THEN the command is handled with refusal code `unsupported`

### Requirement: A sibling app creates a payment through a typed command (REQ-LPP-007)

Integriq MUST offer `OCA\Integriq\Event\PaymentRequestedEvent`, a typed ADR-041 command carrying the source app, a subject reference, the amount, the currency, a description, a redirect URL and optionally a method, a terminal id, a source slug and metadata. Its listener MUST create the payment through the same path as `POST /api/payments` and MUST write the payment intent id, the provider payment id, the checkout URL, the status and whether the source is dormant into the result slot.

#### Scenario: shillinq gets a payment link for an invoice from a background job
- GIVEN a Mollie payment source and a shillinq job without a user session
- WHEN shillinq dispatches `PaymentRequestedEvent` for invoice 2026-0142, EUR 125.00, description "Factuur 2026-0142"
- THEN the result slot holds a payment intent id, the Mollie payment id and a checkout URL, the stored `payment_intent` names shillinq as source app, and Mollie was given integriq's own absolute webhook URL, all without a Nextcloud session
- @e2e exclude a typed command from a background job, no screen of its own; covered by `tests/Unit/EventListener/PaymentRequestedListenerTest.php::testAMolliePaymentFillsTheResultSlot` (phpunit: invoice 2026-0142, EUR 125.00 and the description reach Mollie with integriq's absolute webhook URL, the result slot holds the intent id, Mollie payment id and checkout URL, and the stored intent names shillinq) and `::testTheCommandNeedsNoUserSession` (the listener takes no user session or request)

#### Scenario: no payment source is configured
- GIVEN an instance with no payment source
- WHEN shillinq dispatches the command
- THEN the event is handled with refusal code `no-source` and a reason, and shillinq receives no exception: every request that cannot be served is marked handled with one of `invalid`, `no-source`, `provider-error` or `unsupported` and a reason, and never throws to the caller
- @e2e exclude covered by `tests/Unit/EventListener/PaymentRequestedListenerTest.php::testNoPaymentSourceIsRefusedNoSource` (phpunit); with no active source the command is handled (no exception) with refusal code no-source and a reason naming the missing source, and nothing is saved

### Requirement: Every provider settlement is reported once with its transactions (REQ-LPP-008)

For every payment source whose provider is not `log`, integriq MUST fetch the provider's settlements once a day, MUST store each new settlement as a `payment_settlement` object, and MUST emit one `nl.conduction.payment.settlement` CloudEvent per new settlement with `settlementReference`, `settledAt`, `currency`, `amountGross`, `amountFees`, `amountRefunds`, `amountChargebacks`, `amountNet` and `transactions` (each `providerPaymentId`, `type`, `amount`, `fee`).

#### Scenario: a Mollie payout is reported to shillinq
- GIVEN a live Mollie source and a settlement `st_example0001` of 14 payments, one refund and EUR 4.06 fees
- WHEN the daily settlement pull runs
- THEN one `nl.conduction.payment.settlement` event is emitted whose 15 transaction lines and fees add up to the net EUR 585.49
- @e2e exclude scheduled pull; covered by PHPUnit against recorded Mollie responses

#### Scenario: the pull runs twice
- GIVEN the settlement `st_example0001` was reported yesterday
- WHEN the pull runs again
- THEN no event is emitted for it and no second `payment_settlement` is stored: a settlement is unique per source and settlement reference, and one already stored is never emitted again
- @e2e exclude scheduled pull; covered by PHPUnit

### Requirement: A payment can be taken on a registered point-of-sale device (REQ-LPP-009)

Integriq MUST list the point-of-sale terminals of a payment source to an administrator and MUST create a payment with method `pointofsale` on a given terminal id when the provider binding supports it, without requiring a checkout URL for that method. A binding without a point-of-sale method MUST answer the command with refusal code `unsupported`.

#### Scenario: a shop owner takes a payment on her phone
- GIVEN a Mollie source with the terminal `term_example0001` registered by user anna
- WHEN shillinq dispatches the command with method `pointofsale` and that terminal for EUR 23.50
- THEN a payment is created on the terminal, the result slot holds its provider payment id and no checkout URL, and its capture arrives later as an `nl.conduction.payment.status` event
- @e2e exclude a typed command answered on a payment terminal, no screen of ours; covered by `tests/Unit/EventListener/PaymentRequestedListenerTest.php::testAPointOfSalePaymentGoesToTheTerminal` (phpunit: method pointofsale and terminal term_example0001 reach Mollie, the result slot holds the provider payment id and no checkout URL, the stored intent keeps the terminal) and `tests/Unit/Service/PaymentIntentServiceTest.php::testHandleWebhookCapturedStatusEmitsShapedEvent` (a paid payment emits one status event)

#### Scenario: the provider has no point-of-sale method
- GIVEN a source on the `log` provider
- WHEN shillinq asks for a point-of-sale payment
- THEN the refusal code is `unsupported`, so shillinq can show the checkout as a QR code instead
- @e2e exclude covered by `tests/Unit/EventListener/PaymentRequestedListenerTest.php::testPointOfSaleOnTheLogProviderIsUnsupported` (phpunit); a pointofsale command on a log-provider source answers no result, refusal code unsupported, and stores nothing

#### Scenario: an administrator looks up the terminals of a source
- GIVEN an administrator with the `payments.create` action
- WHEN they request `GET /api/payments/sources/mollie-live/terminals`
- THEN the terminals of that Mollie account are listed with id, label and status, and a user without the action receives HTTP 403
- @e2e exclude API route without a screen; covered by Newman
