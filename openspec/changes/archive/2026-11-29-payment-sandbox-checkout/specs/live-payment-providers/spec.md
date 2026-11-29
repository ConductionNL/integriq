# Delta: live-payment-providers

## ADDED Requirements

### Requirement: A log-provider payment is settled on the sandbox checkout (REQ-LPP-010)

The log provider MUST give each payment a checkout address on integriq's own sandbox checkout route and a provider payment id with a random part that cannot be derived from earlier ids. Opening that checkout for a payment whose provider is `log` MUST settle it as `paid` through the same status path a verified webhook takes, so the `lastOutcome` guard applies and at most one `captured` status event is emitted, and MUST then redirect the payer to the payment's return address (an absolute http(s) address), or to the instance root when it has none. A payment on any other provider, or an id integriq does not know, MUST NOT be settled and MUST answer 404.

#### Scenario: The payer returns from the sandbox checkout as paid
- GIVEN an open payment of EUR 25.00 created on a `log` source with return address `https://portal.example/done`
- WHEN the payer opens its checkout address
- THEN the payment is stored with status `paid` and outcome `captured`
- AND one `nl.conduction.payment.status` event with outcome `captured` is emitted
- AND the payer is redirected to `https://portal.example/done`

#### Scenario: A second visit changes nothing
- GIVEN a log-provider payment already settled through its checkout
- WHEN the checkout is opened again
- THEN no second status event is emitted and the payer is redirected again

#### Scenario: A live payment is never settled by the sandbox checkout
- GIVEN a payment created on a `mollie` source
- WHEN someone opens the sandbox checkout route with its provider payment id
- THEN the payment is unchanged and the answer is 404
