# Design: webhook-intake-in-integriq

## D1 · Who owns what

| Concern | Owner after this change |
|---|---|
| Public address, admission, challenge | integriq |
| Signature check | integriq calls OpenRegister `verifyHmac(HmacCheck)` |
| Stored secret | OpenRegister credential broker (unchanged) |
| Traffic log | integriq |
| Delivery storage, retry, replay, dedup | integriq |
| Running the flow | OpenRegister flow engine, started through `FlowRunStarterInterface` |
| Address token stamping on flow save | OpenRegister (unchanged), read by integriq |
| Outgoing webhooks (`Webhook`, `WebhookLog`) | OpenRegister, out of scope (open question 1) |

## D2 · Address scheme

`POST|GET /apps/integriq/api/hooks/{token}` and `.../{token}/{path}`, with `token` 32 lowercase
hex, `path` anything after it (bound as `request.path` and `request.segments`, as today).

The token is the same one OpenRegister stamps on the trigger node when the flow is saved
(`FlowWebhookSecrets::stamp`). integriq resolves a token to its flow and node through a read
contract (`FlowWebhookTargetReaderInterface`, counterpart change D2). Keeping the token means an
old address and a new address name the same trigger, so the alias in D8 needs no mapping table.

## D3 · Admission

Order, each step answering the same 404/401 shape as today when it refuses:

1. Token shape, then target lookup. Unknown or disabled: 404, no body.
2. Body size limit (1 MiB default, per node `maxBytes`) before the body is parsed.
3. Profile authentication (`authentication: profile`) or the legacy shared secret.
4. Signature: integriq builds an `HmacCheck` from the node's `verification` block
   (`algorithm`, `encoding`, `header`, `prefix`, `signedContent`, `credentialRef`,
   `secretSelector`, `alternatives`) and the raw bytes, and calls `verifyHmac`. False on every
   alternative: 401.
5. Delivery id from `deliveryId.header`, or a hash of the signed content when absent.

Every outcome, including a refusal, writes one traffic log row (D4) before the answer is sent.

## D4 · Traffic log

An OpenRegister object of schema `webhookDelivery` in integriq's register (ADR-001, no own
table). Fields:

| Field | Note |
|---|---|
| `receivedAt` | server time |
| `tokenHash` | sha256 of the token; the token itself is a bearer value and is never stored |
| `flow`, `node` | when resolved |
| `outcome` | `admitted`, `duplicate`, `refused`, `failed`, `replayed` |
| `reason` | a fixed code: `unknown-token`, `too-large`, `bad-signature`, `bad-profile`, `malformed`, `run-not-started` |
| `status` | HTTP status answered |
| `deliveryId` | as sent |
| `bodySha256`, `bodyBytes` | always |
| `body` | only while retention allows (open question 5), never for a refused call |
| `headers` | an allowlist only: `Content-Type`, `User-Agent`, the delivery id and event-type headers the node names. Never `Authorization`, a signature header, a cookie or a header the node marks secret |
| `run` | the flow run id |
| `durationMs` | |

Retention by a daily background job: 30 days, 90 for `refused` and `failed` (open question 4).
The page reads this schema; RBAC on data is OpenRegister's (ADR-022): administrators only.

## D5 · Storage, queueing, retry and dedup

1. An admitted delivery is written as its log row with `outcome: admitted` and the body.
2. integriq calls `FlowRunStarterInterface::start(flowId, trigger: 'webhook', context, idempotencyKey)`
   with `idempotencyKey = sha256(token | deliveryId)`. OpenRegister answers the run id, or the
   existing run id for a key it has seen (dedup moves into the contract, durable, see the
   counterpart design D3).
3. When the contract throws or is unavailable, the row becomes `failed / run-not-started`, the
   caller gets 202 (the delivery is stored), and a background job retries at 1, 5, 30 and 120
   minutes. After the last try the row stays `failed` and is shown on the page.
4. A synchronous flow (one that declares a response, `flow-webhook-delivery` "A webhook returns a
   result") is started with `mode: sync`; the answer is the run's declared response. Sync runs are
   not retried: the caller already has its answer.

## D6 · Replay

`POST /api/hooks/deliveries/{id}/replay`, session-only, ADR-023 action `webhooks.replay`. It
starts a new run from the stored body with a new idempotency key and writes a `replayed` row that
points at the original. No signature check (the original was verified); no replay once the body
is gone.

## D7 · UI

Manifest page `webhook-traffic` (type `index` over `webhookDelivery`, columns time, flow, outcome,
status, delivery id) and its detail page with the replay action. No custom Vue. OpenRegister's
pages `/webhooks` and `/webhooks/logs` show outgoing webhooks and are not touched (open question 1).

## D8 · Moving the existing addresses without breaking providers

Phase A (this change, integriq release N): integriq serves the new addresses. Nothing points at
them yet.

Phase B (OpenRegister release M, counterpart): OpenRegister's `flowWebhook#receive` and
`#challenge` stop admitting and instead forward the raw call to integriq's intake in-process
(`WebhookIntakeInterface`, an integriq-registered service resolved through the container). The
provider sees no change. The same release makes `OpenRegisterWebhookFlows` register the integriq
address, so the daily ensure pass moves every registered provider to the new address.

Phase C (OpenRegister release M+2, open question 2): the old routes are removed. A provider still
on the old address gets 404 and the ensure pass will already have moved it.

A webhook registered by hand at a provider (not through a source) is only moved by a person. The
traffic page lists deliveries that arrived through the forwarded old address (`via: alias`) so an
administrator can find them before Phase C.

## D9 · Configuration packages

No change to the trigger node. A package keeps declaring:

```json
{ "id": "trigger", "type": "openregister.trigger-webhook", "config": { "verification": { ... } } }
```

The node type keeps its name, because the node is still a flow engine node and the flow is still
an OpenRegister flow. Only the address that `source.configuration.webhook` registers changes, and
that is computed, not declared.

## D10 · What this change does not do

- It does not touch OpenRegister's receiver (the counterpart change does, in order).
- It does not port the provider-named receivers (open question 6).
- It does not add anything provider-named.
