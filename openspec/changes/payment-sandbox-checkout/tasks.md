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
- [ ] Live: a buildiq form fee walks raised -> sandbox checkout -> paid on a sandbox instance (buildiq `forms-fee-on-submit` T07)
