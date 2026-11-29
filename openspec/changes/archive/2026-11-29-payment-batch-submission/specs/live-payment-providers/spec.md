# live-payment-providers delta: payment-batch-submission

## ADDED Requirements

### Requirement: REQ-LPP-011 A sibling app submits a payment batch through a typed command

Integriq SHALL answer a `PaymentBatchRequestedEvent` by submitting the batch's credit
transfers to the binding of the resolved payment source, and SHALL write the provider's batch
id and one result per submitted line (`lineRef`, `providerPaymentId`, `status` `accepted` or
`refused`, `reason`) into the event's result slot, in the order submitted. A binding without
a batch method SHALL be refused with code `unsupported`, an invalid batch with `invalid`, a
missing source with `no-source` and a provider failure with `provider-error`; nothing SHALL be
thrown to the caller. A refused line SHALL NOT refuse the batch. The `log` binding SHALL make
no network call and read no secret.

#### Scenario: A batch on the log sandbox is accepted line by line

- **GIVEN** a payment source on the `log` provider
- **WHEN** shillinq dispatches a batch of two lines with valid IBANs
- **THEN** the result holds a provider batch id, `dormant` true and two accepted lines, each with a provider payment id

#### Scenario: A refused line is named and the rest stay accepted

- **GIVEN** the same batch where one line's IBAN fails the check
- **WHEN** it is submitted
- **THEN** that line is `refused` with the reason and no provider payment id, and the other line is `accepted`

#### Scenario: A binding without outgoing transfers refuses the batch

- **GIVEN** a payment source on the `mollie` provider
- **WHEN** a batch is dispatched
- **THEN** the command is handled with refusal code `unsupported`
