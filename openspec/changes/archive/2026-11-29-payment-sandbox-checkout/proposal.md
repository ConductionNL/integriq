# Proposal: payment-sandbox-checkout

## Why

The log payment provider hands out a checkout address on a host that does not exist (`sandbox.payment.example`), and a payment on it can only reach `paid` when a test seeds `mockStatuses` in the source. So on a sandbox or CI instance nobody can walk a fee from "raised" to "paid" end to end: buildiq `forms-fee-on-submit` T07 ("returns as paid with integriq's log provider") cannot pass as written.

Decided 29 Nov 2026 (coordinator, delegated by Ruben, option (a) of the buildiq T07 question): shillinq gets an admin switch "sandbox payments" (off by default) that hands out the log provider's sandbox checkout, and integriq's log provider settles the payment when the payer returns through it.

## What changes

- The log provider's checkout address is integriq's own sandbox checkout route, and its synthetic payment ids carry a random part, so an id cannot be guessed from the counter.
- Opening the sandbox checkout of a log-provider payment settles it as paid through the same path a verified webhook takes (one status event, the `lastOutcome` guard), then sends the payer to the payment's return address.
- A payment on any other provider, or an unknown id, is never settled this way.

## Out of scope

The shillinq switch itself (shillinq change `sandbox-payments-switch`). Mollie and every live provider are unchanged.
