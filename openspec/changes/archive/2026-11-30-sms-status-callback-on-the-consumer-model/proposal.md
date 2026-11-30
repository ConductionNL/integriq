# Proposal: sms-status-callback-on-the-consumer-model

kind: code. The same consumer model as `notifynl-inbound-on-the-consumer-model` (approved 2026-10-04), for the CM.com, MessageBird and Twilio delivery receipts. Decision: FINISH-ORDER DECISIONS, 29 Nov 2026 (coordinator, delegated by Ruben), option (a).

## Why

`POST /api/sms/{provider}/status/{token}` is a public page, but `SmsStatusCallbackService::sourceFor()` read the SMS sources with RBAC on as the anonymous vendor. It found none, so every Twilio and MessageBird receipt answered 401 (live on 2026-11-29: the same signed callback answered 401 anonymous and 200 with an admin session; `tests/e2e/sms-providers.spec.ts` "a signed Twilio delivery receipt marks the message delivered").

## What changes

- A new webhook connection, `sms-status-webhook` ("SMS delivery receipts"), listed on the webhook connections settings like the others. It holds only the account receipts are stored as; its account needs `read` and `update` on `sms_message`, and read on the SMS sources.
- `WebhookGate::identifyAccount()` resolves that connection's consumer, account and rights with the same 503 and admin alert as `identify()`, but without a body signature: the receipt is picked by its route token and checked against the vendor's signature with the source's own signing key, which no scheme of the shared signature service reproduces. The caller makes that check before its first write.
- `SmsStatusController` runs the source lookup, the vendor signature check and the message write inside `WebhookGate::deliver()`, as that account. A wrong token or a bad signature still answers 401 before anything is written; a refused write answers 503 so the vendor delivers again. No system context, RBAC stays on.

## Capabilities

### Modified Capabilities

- `notifynl-sms-channel`: REQ-SMSP-006 added.
