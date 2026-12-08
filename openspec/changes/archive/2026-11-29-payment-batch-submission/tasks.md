# Tasks: payment-batch-submission

Kind: code. Size S. Dependency of shillinq `fees-payments-and-the-contract-register` 4.1-4.5.

- [x] 1 `PaymentBatchProviderInterface` and the `log` binding's batch method (IBAN check, positive amount, a refused line names its reason). Test: `LogPaymentProviderBatchTest`.
- [x] 2 `PaymentBatchRequest` validates and normalises a batch; `PaymentBatchService::submitBatch()` (through `PaymentSourceResolver`, shared with `PaymentIntentService`) resolves the source and binding and refuses a binding without a batch method. Tests: `PaymentBatchRequestTest`, `PaymentBatchServiceTest`.
- [x] 3 `PaymentBatchRequestedEvent` and `PaymentBatchRequestedListener`, registered in `EventListenerBindings`. Test: `PaymentBatchRequestedListenerTest` (result slot, every refusal code, nothing thrown).
Not in this change: a real bank or PSP binding for outgoing credit transfers (a PSD2 payment initiation bulk endpoint). Which provider is Ruben's choice, as for the PSD2 aggregator; queued in COORDINATOR-QUEUE.md (29 Nov). Until then the `log` binding is the only one with the batch method.
