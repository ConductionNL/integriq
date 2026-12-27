# Tasks: messaging-payment-command-settlements-and-point-of-sale

Kind: code. Size M. Halves for shillinq `receivables-payment-links` and `receivables-provider-payouts` (rows shillinq `sal-pay-link`, `rec-payment-request`, `rec-psp-payouts`, `sal-tap-to-pay`).

## Implementation tasks

### Task 1: The payment command event
- **spec_ref**: `openspec/changes/messaging-payment-command-settlements-and-point-of-sale/specs/live-payment-providers/spec.md#requirement-a-sibling-app-creates-a-payment-through-a-typed-command-req-lpp-007`
- **files**: `lib/Event/PaymentRequestedEvent.php`, `lib/EventListener/PaymentRequestedListener.php`, `lib/AppInfo/Application.php`, `lib/Service/PaymentIntentService.php`
- **acceptance_criteria**:
  - GIVEN a Mollie source WHEN shillinq dispatches the event for EUR 125.00 THEN the result slot holds the payment intent id, the provider payment id and a checkout URL, and the `payment_intent` carries integriq's own webhook URL
  - GIVEN no payment source WHEN the event is dispatched THEN it is handled with refusal code `no-source` and nothing is thrown to the caller
- [x] Implement
- [x] Test (PHPUnit with the real event class and `LogPaymentProvider`): `tests/Unit/EventListener/PaymentRequestedListenerTest.php`. The one dispatch against a Mollie test key stays a human check on a dev instance.

### Task 2: Settlement fetch on the provider seam
- **spec_ref**: `openspec/changes/messaging-payment-command-settlements-and-point-of-sale/specs/live-payment-providers/spec.md#requirement-every-provider-settlement-is-reported-once-with-its-transactions-req-lpp-008`
- **files**: `lib/Service/Payment/PaymentProviderInterface.php`, `lib/Service/Payment/MolliePaymentProvider.php`, `lib/Service/Payment/LogPaymentProvider.php`
- **acceptance_criteria**:
  - GIVEN a recorded Mollie settlements response with payments, one refund and fees WHEN `fetchSettlements()` runs THEN it returns one settlement whose transaction lines add up to the net amount
- [x] Implement
- [x] Test (PHPUnit against recorded Mollie responses)

### Task 3: Store, emit and schedule settlements
- **spec_ref**: `openspec/changes/messaging-payment-command-settlements-and-point-of-sale/specs/live-payment-providers/spec.md#requirement-every-provider-settlement-is-reported-once-with-its-transactions-req-lpp-008`
- **files**: `lib/Service/Payment/PaymentSettlementService.php`, `lib/BackgroundJob/PaymentSettlementPullJob.php`, `appinfo/info.xml`, `lib/Settings/integriq_register.json` (`payment_settlement`, with an `authorization` block that keeps it to administrators, following `lib/Settings/register.d/99-mail-schemas-lockdown.json`; `payment_intent` has no such block today)
- **acceptance_criteria**:
  - GIVEN a settlement pulled yesterday WHEN the job runs again THEN no second `nl.conduction.payment.settlement` event is emitted
  - GIVEN a source on the `log` provider WHEN the job runs THEN it is skipped
- [x] Implement
- [x] Test (PHPUnit; `occ background-job:list` shows the job after upgrade on a dev instance): PaymentSettlementServiceTest 5/5; live pass 2026-11-17, after `occ upgrade` on a fresh NC 34.0.6 instance `background-job:list` shows `PaymentSettlementPullJob`, and it survived the first cron run.

### Task 4: Point-of-sale payments and the terminal list
- **spec_ref**: `openspec/changes/messaging-payment-command-settlements-and-point-of-sale/specs/live-payment-providers/spec.md#requirement-a-payment-can-be-taken-on-a-registered-point-of-sale-device-req-lpp-009`
- **files**: `lib/Service/Payment/*.php`, `lib/Controller/PaymentsController.php`, `appinfo/routes.php`, `lib/Settings/integriq_register.json` (`payment_intent.terminalId`)
- **acceptance_criteria**:
  - GIVEN a Mollie source with one terminal WHEN a command asks for method `pointofsale` on that terminal THEN a payment is created without a checkout URL and the result says so
  - GIVEN the `log` provider WHEN the same command is dispatched THEN the refusal code is `unsupported`
- [x] Implement
- [x] Test (PHPUnit; Newman for the terminal list route, including a 403 for a user without `payments.create`)
  > 2026-11-25, live (sandbox Nextcloud 34.0.6 + MariaDB, OpenRegister main 292aa09d): Newman `tests/postman/integriq-payment-terminals.postman_collection.json` 11/11, two runs in a row. An administrator gets `{"terminals": []}` from a `log` source, an unknown source answers 404 `not_found`, a signed-in user without `payments.create` answers 403 ("Action 'payments.create' requires admin rights") with no terminals, and an anonymous call answers 401. PHPUnit `--filter Payment` 104/104, exit 0. On a `mollie` source the live run found that OpenRegister's broker refused `GET /v2/terminals`, `/v2/profiles/me` and `/v2/settlements` ("no allow-rule matches"), so the terminal list, the key check and the settlement pull could not work on any instance. Fixed in openregister#11310, which adds six read-only rules. With it applied, the calls reach api.mollie.com, which answers the dummy key with its own 400. A real terminal list needs a Mollie key and stays with task 1's Mollie dispatch.

### Task 5: Seed, docs and strings
- **spec_ref**: `openspec/changes/messaging-payment-command-settlements-and-point-of-sale/specs/live-payment-providers/spec.md#requirement-every-provider-settlement-is-reported-once-with-its-transactions-req-lpp-008`
- **files**: `lib/Settings/integriq_seed_data.json`, `docs/features/`, `l10n/nl.json`, `l10n/en.json`
- **acceptance_criteria**:
  - GIVEN the demo data WHEN it is loaded THEN the settlement `st_example0001` is present with 15 lines
- [x] Implement
- [x] Test (PHPUnit on the seed; the docs page lists the three event types and their fields)
- note: the seed row sits on the demo source `payment-sandbox` (provider `mollie` on the row, as a pull of a Mollie account stores it; the source itself stays on `log`, so no pull runs for it). `PaymentSettlementSeedTest` checks the 15 lines, that they add up to the net, and that the row validates against the register schema. `docs/features/payments.md` lists the three messages and their fields. No new UI strings, so `l10n/` is unchanged.

## Verification
- [x] `openspec validate messaging-payment-command-settlements-and-point-of-sale --strict` passes
- [x] `composer check:strict` once before push; PHPUnit and Newman exit codes read
  > 2026-12-05, live (NC 34.0.6, PostgreSQL 16.16, OpenRegister main 2.2.0-dev.71, development 1be58255): `COMPOSER_PROCESS_TIMEOUT=0 composer check:strict` exit 0 on the full tree (phpcs, phpmd, psalm, phpstan clean; PHPUnit 11588 tests, 8 skipped, 0 failures); `npm run lint` exit 0 (0 errors, 117 warnings). Newman `integriq-payment-terminals.postman_collection.json` exit 0, 8 requests, 11/11 assertions.
- [x] A shillinq developer confirms the event and field names against `receivables-payment-links` and `receivables-provider-payouts`
  - Checked 5 Dec 2026 (or-07 overflow) against shillinq development a2cd9db, no change needed on either side. Command: `IntegriqPaymentAdapter::COMMAND_EVENT` is `OCA\Integriq\Event\PaymentRequestedEvent`, built with named arguments that all exist on the constructor (`sourceApp`, `subjectRef`, `amountValue`, `amountCurrency`, `description`, `redirectUrl`, `method`, `metadata`, `correlationId`); it reads `isHandled()`, `getResult()` (`paymentIntentId`, `providerPaymentId`, `checkoutUrl`, `paymentStatus`, `dormant`) and `getRefusal()` (`code`, `reason`; `no-source` and `unsupported` read as not set up), the keys `setResult`/`setRefusal` write. Status: `nl.conduction.payment.status` with `paymentIntentId`, `outcome`, `errorCode`, `errorMessage`, `settlementReference`, `gatewayFeeAmount`, as `IntegriqCloudEventListener` documents. Settlements: `nl.conduction.payment.settlement` carries `SettlementMapper`'s `settlementReference`, `settledAt`, `currency`, `amountGross`, `amountFees`, `amountRefunds`, `amountChargebacks`, `amountNet` and `transactions` (`providerPaymentId`, `type` payment/refund/chargeback, `amount`, `fee`), which is what `PayoutIntakeService::record()` reads; `provider` and `administrationId` are optional there and default.
