# Tasks: payment-sandbox-checkout

Kind: code. Size S. Dependency of buildiq `forms-fee-on-submit` T07 and shillinq `sandbox-payments-switch`.

## Implementation tasks

### Task 1: The log provider points at integriq's sandbox checkout
- **spec_ref**: `openspec/changes/payment-sandbox-checkout/specs/live-payment-providers/spec.md#requirement-a-log-provider-payment-is-settled-on-the-sandbox-checkout-req-lpp-010`
- **files**: `lib/Service/Payment/LogPaymentProvider.php`
- **acceptance_criteria**:
  - GIVEN a log source WHEN a payment is created THEN its checkout URL is integriq's `sandbox/checkout/{id}` route and its id is `MOCK-PAY-<n>-<16 hex>`
- [x] Implement
- [x] Test (PHPUnit)

### Task 2: Settle on return
- **spec_ref**: `openspec/changes/payment-sandbox-checkout/specs/live-payment-providers/spec.md#requirement-a-log-provider-payment-is-settled-on-the-sandbox-checkout-req-lpp-010`
- **files**: `lib/Service/PaymentIntentService.php`, `lib/Service/PaymentIntentServiceInterface.php`, `lib/Controller/SandboxCheckoutController.php`, `appinfo/routes.php`
- **acceptance_criteria**:
  - GIVEN an open log-provider payment WHEN its sandbox checkout is opened THEN it is stored `paid`, one `captured` status event is emitted and the payer is redirected to its return address
  - GIVEN the same checkout opened twice THEN the second visit emits no second event
  - GIVEN a Mollie payment or an unknown id THEN nothing is settled and the answer is 404
- [x] Implement
- [x] Test (PHPUnit)
- [x] Live: a buildiq form fee walks raised -> sandbox checkout -> paid on a sandbox instance (buildiq `forms-fee-on-submit` T07)
  - Live 29 Nov 2026, the whole walk (b-buildiq, about 12:00Z; NC 34 on MariaDB over https; OpenRegister main after openregister#11435; portaliq, dossiq, shillinq, integriq and buildiq development). The form fee was raised (dossiq payFee 201), integriq's sandbox checkout answered 303 and settled the payment, and shillinq captured it. The three cross-app reds it found were merged as shillinq#3421, dossiq#7183 and portaliq#3008. What is left of buildiq T07/T08 (the return page reading dossiq's hourly projection) is buildiq's and dossiq's to finish, not integriq's.
  - Live 29 Nov 2026, integriq's half alone (live-integriq-1; NC 34.0.6, MariaDB, OpenRegister main 232b9774): a log-provider payment raised through `POST /api/payments` got a `MOCK-PAY-1-<16 hex>` id and the `sandbox/checkout/{id}` URL. The first visit answered 303 to the return address, and the payment was stored `paid` with `lastOutcome: captured`. A second visit redirected again and wrote nothing (the row's `updatedAt` stayed at the first visit). An unknown id answered 404.
  - Found and fixed in the same PR: a payment request naming a seeded source by slug (`ideal-ouderbijdrage`) answered 502 "no active payment source", because the demo data keeps that slug in `@self` only. `resolveSource()` now falls back to the metadata slug, as `ConnectionStore::findSourceBySlug()` does, and the refusal names the `integriq` register instead of `openconnector`.
