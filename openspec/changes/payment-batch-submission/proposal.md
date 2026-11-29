# A payment batch is submitted through a provider

## Why

shillinq `fees-payments-and-the-contract-register` (REQ-FPCR-004, tasks 4.1-4.5) submits an
approved payment run to a payment provider instead of only exporting a pain.001 file, and
reads each line's own result back. Shillinq holds no provider credentials and speaks no
provider protocol, the same boundary as the single payment command (REQ-LPP-007). Integriq
has no batch capability yet: `PaymentProviderInterface` creates one incoming payment at a time.

## What changes

- An optional binding seam, `PaymentBatchProviderInterface`, beside `PaymentProviderInterface`
  (as `PaymentProviderProbeInterface` is), so a binding written against the old interface
  keeps compiling. A binding that has no outgoing credit transfers does not implement it.
- The `log` sandbox binding implements it: no network call, no secret; it accepts a line whose
  IBAN passes the ISO 13616 check and whose amount is positive, and refuses any other line
  with the reason, so the per-line refusal path is testable without a bank.
- `PaymentBatchService::submitBatch()` validates the batch, resolves the source and its
  binding, and refuses with `unsupported` when the binding has no batch method (Mollie).
- A typed command, `PaymentBatchRequestedEvent`, answered by `PaymentBatchRequestedListener`:
  a sibling app dispatches it without a Nextcloud session and reads the batch id and the
  per-line results from its result slot, or a refusal code (`invalid`, `no-source`,
  `unsupported`, `provider-error`). Nothing is thrown to the caller.

## The per-line result shape (agreed for shillinq 4.1)

Request: `batchRef`, `debtorIban`, `executionDate` (Y-m-d), optional `sourceSlug`, and
`lines[]` of `{lineRef, amount{value, currency}, creditorName, creditorIban, creditorBic?,
remittanceInformation?, endToEndId?}`.

Result: `{providerBatchId, provider, dormant, lines[]}` with one entry per submitted line, in
order: `{lineRef, providerPaymentId, status, reason}`, where `status` is `accepted` or
`refused`, `providerPaymentId` is empty for a refused line and `reason` is empty for an
accepted one. A partially accepted batch is a result, not a refusal.

## Impact

- New: `lib/Service/Payment/PaymentBatchProviderInterface.php`,
  `lib/Service/Payment/PaymentBatchRequest.php`, `PaymentBatchService(Interface).php`, `PaymentSourceResolver.php` (source and binding resolution moved out of `PaymentIntentService`), `lib/Event/PaymentBatchRequestedEvent.php`,
  `lib/EventListener/PaymentBatchRequestedListener.php`.
- Changed: `LogPaymentProvider`, `PaymentIntentService` (uses the resolver), `EventListenerBindings`, `ServiceBindings`.
- No schema change: integriq stores no batch; the caller records the result per line.
