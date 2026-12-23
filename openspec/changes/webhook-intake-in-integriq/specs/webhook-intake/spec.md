## ADDED Requirements

### Requirement: integriq receives incoming flow webhooks on its own address (REQ-WHI-001)

integriq MUST serve `POST` and `GET` on `/api/hooks/{token}` and `/api/hooks/{token}/{path}`,
where `token` is 32 lowercase hex characters, as public routes without a Nextcloud session. The
token MUST be the one OpenRegister stamps on the flow's `openregister.trigger-webhook` node, read
through OpenRegister's `FlowWebhookTargetReaderInterface`. An unknown token, a disabled flow or a
node that is not a webhook trigger MUST answer 404 with no body. A `GET` MUST answer the node's
declared challenge and start no run. `path` MUST be bound as `request.path` and
`request.segments`, as OpenRegister binds it today.

#### Scenario: A delivery to a known token starts the flow
@e2e exclude public endpoint with no screen, covered by PHPUnit with a fake run starter
- **GIVEN** a saved flow whose webhook trigger has token `t`
- **WHEN** a signed POST arrives at `/api/hooks/t`
- **THEN** one run of that flow is started with trigger `webhook` and the request bound as its input

#### Scenario: An unknown token answers 404
@e2e exclude public endpoint with no screen, covered by PHPUnit
- **GIVEN** no flow carries token `u`
- **WHEN** a POST arrives at `/api/hooks/u`
- **THEN** the answer is 404 with no body and no run is started

#### Scenario: A challenge starts no run
@e2e exclude public endpoint with no screen, covered by PHPUnit
- **GIVEN** a trigger that declares a challenge
- **WHEN** a GET arrives at its address
- **THEN** the declared challenge is answered and no run is started

### Requirement: The signature is verified through the credential broker's generic HMAC check (REQ-WHI-002)

integriq MUST verify a delivery by building a `HmacCheck` from the node's `verification` block
and the raw request bytes, and calling OpenRegister's `CredentialBrokerHmacInterface::verifyHmac`.
Each entry of `alternatives` MUST be tried in order; the delivery is admitted when one answers
true. integriq MUST NOT read the stored secret itself. The body MUST NOT be parsed before the size
limit and the signature check have passed. Every refusal MUST answer the same status and body,
whatever the reason.

#### Scenario: A wrong signature is refused before the body is read
@e2e exclude public endpoint with no screen, covered by PHPUnit
- **GIVEN** a trigger with `verification` naming `X-Hub-Signature-256`
- **WHEN** a delivery arrives with a signature made under another secret
- **THEN** the answer is 401, the body is not parsed and no run is started

#### Scenario: The second alternative admits the delivery
@e2e exclude public endpoint with no screen, covered by PHPUnit
- **GIVEN** a trigger with a primary credential and one alternative
- **WHEN** a delivery is signed under the alternative's secret
- **THEN** it is admitted

### Requirement: Every incoming call is logged without its secrets (REQ-WHI-003)

integriq MUST write one `webhookDelivery` object for every call to a hook address, admitted or
refused, before the answer is sent. The object MUST carry the receive time, the sha256 of the
token, the flow and node when resolved, the outcome, a fixed reason code, the status answered, the
delivery id, the body's sha256 and size, the duration and the run id. It MUST NOT carry the token,
a signature, an `Authorization` or cookie header, or any header the node marks secret; headers are
stored from an allowlist only. The body MUST NOT be stored for a refused call. A background job
MUST delete objects past their retention.

#### Scenario: A refused call is logged with its reason and without its signature
@e2e exclude covered by PHPUnit; the page is covered by REQ-WHI-005
- **GIVEN** a delivery with a bad signature
- **WHEN** it is refused
- **THEN** a `webhookDelivery` with outcome `refused` and reason `bad-signature` exists, and it holds neither the signature header nor the body

#### Scenario: Old rows are removed
@e2e exclude background job, covered by PHPUnit
- **GIVEN** an admitted delivery older than the retention period
- **WHEN** the retention job runs
- **THEN** that object no longer exists

### Requirement: A delivery is stored, deduplicated and retried (REQ-WHI-004)

An admitted delivery MUST be stored before its run is started. integriq MUST start the run through
OpenRegister's `FlowRunStarterInterface` with an idempotency key derived from the token and the
delivery id, so a repeated delivery answers the first run id and starts no second run, also after
a restart. When the run cannot be started the delivery MUST answer 202, be marked `failed` with
reason `run-not-started`, and be retried by a background job with backoff. A flow that declares a
response MUST be started synchronously, answer the run's response and not be retried.

#### Scenario: A repeated delivery id starts one run
@e2e exclude covered by PHPUnit with a fake run starter
- **GIVEN** a delivery with id `d` that started run `r`
- **WHEN** the provider sends `d` again
- **THEN** the answer names run `r` and no second run is started

#### Scenario: An unavailable engine is retried
@e2e exclude covered by PHPUnit
- **GIVEN** a run starter that throws
- **WHEN** an admitted delivery arrives
- **THEN** the caller gets 202, the delivery is `failed`, and the retry job starts the run once the starter answers

### Requirement: Administrators see and replay incoming webhook traffic (REQ-WHI-005)

integriq MUST ship a "Webhook traffic" index page over `webhookDelivery`, filterable on flow,
outcome and time, and a detail page. Only administrators MUST see them. The detail page MUST offer
"Replay" for a delivery whose body is still stored, behind the ADR-023 action `webhooks.replay`;
a replay MUST start a new run from the stored body and write a `replayed` object that points at the
original.

#### Scenario: An administrator replays a failed delivery
@e2e tests/e2e/webhook-traffic.spec.ts
- **GIVEN** a failed delivery whose body is stored
- **WHEN** the administrator opens it and clicks Replay
- **THEN** a new run is started and a `replayed` row pointing at the original appears in the list

### Requirement: Sources register the integriq address (REQ-WHI-006)

`OpenRegisterWebhookFlows` MUST build a flow's webhook address as integriq's `/api/hooks/{token}`,
so the `integriq.source-webhook-ensure` pass moves every registered provider to the new address
through its normal fingerprint change. Configuration packages MUST NOT change: they keep declaring
the `openregister.trigger-webhook` node with the same config.

#### Scenario: The ensure pass moves a registration to the new address
@e2e exclude covered by PHPUnit with a fake call engine
- **GIVEN** a source whose webhook is registered at OpenRegister's address
- **WHEN** the ensure pass runs after this change
- **THEN** the old registration is deleted and a new one is created at integriq's address
