# webhook-intake-in-integriq

Counterpart: openregister `openspec/changes/webhook-intake-leaves-openregister/`. Both changes
ship together; this one goes first.

## Open questions for Ruben

Not decided here. Each has a proposed default that the design assumes until answered.

1. **Outgoing webhooks.** OpenRegister's `/webhooks` and `/webhooks/logs` pages, the `Webhook`
   and `WebhookLog` entities and `/api/webhooks/*` are OUTGOING: OpenRegister posting its own
   object events to a subscriber URL, with retries. They are not the incoming flow hooks. Do they
   move to integriq too, or does OpenRegister keep them? Default here: they stay in OpenRegister
   and are out of scope. This change moves the incoming side only.
2. **Alias period for the old addresses.** Providers (GitHub, Jira, Tempo) hold
   `/apps/openregister/api/flows/hooks/{token}[/{path}]` today. Default: OpenRegister forwards
   those addresses to integriq for **two minor releases** after integriq takes over, and the
   daily `integriq.source-webhook-ensure` pass re-registers every provider at the new address
   during that period. Is two releases right, or do you want a date (for example 90 days)?
3. **Address shape.** Default: `/apps/integriq/api/hooks/{token}[/{path}]`, the same token. Do
   you want the token kept (so a forwarded call needs no lookup table) or new tokens issued?
   Default: keep the token.
4. **Traffic log retention.** Default: 30 days for every delivery, 90 days for refused and
   failed ones. Fine, or do you want one number?
5. **Body storage.** Default: the body is stored for 7 days (needed for a replay), then only its
   hash and size are kept. Or never store bodies at all, and give up replay?
6. **The existing provider-named receivers** (`jiraWebhook#receive`, `tempoWebhook#*`,
   `issueTrackerWebhook#github`). Default: they are retired by WP7 of
   `integrations-as-flow-configuration` as planned and do not move onto the new intake. Confirm.
7. **The other public receivers** (`intakeChannels#inbound`, `cloudEventReceiver#receive`,
   `cti#events`, `payments#webhook`, `notifyNl#inbound`, `peppol#inbound`). Default: they keep
   their own addresses; folding them into the generic intake is a later change. Confirm.

## Why

Ruben, 23 Dec 2026: "webhooks do feel like something integriq and not open register should
handle" and "integriq should be the one to trigger flows, and also log incoming webhook traffic".

Today OpenRegister receives every incoming flow webhook (`FlowWebhookController` and the eight
`Controller/Support/FlowWebhook*` collaborators, added 14 Nov in
`flow-calendar-and-webhook-triggers`). It checks the token, verifies the signature through
`WebhookProfileVerifier`, deduplicates the delivery in a cache for 24 hours and queues a run. It
keeps no record of the call: a refused or malformed delivery leaves only a log line. An
administrator who asks "did GitHub call us at 14:02, and what did we answer?" has no screen to
look at.

integriq is the app that talks to outside systems. It already registers the webhooks at the
provider (`source-webhook-registration`), holds the provider sources and ships the configuration
packages that declare the webhook triggers. The intake belongs next to them.

## What changes

- integriq serves the public addresses `/api/hooks/{token}` and `/api/hooks/{token}/{path}` (POST
  for a delivery, GET for a declared challenge). Both are `#[PublicPage]`, `#[NoCSRFRequired]`,
  and every refusal is the same undifferentiated answer.
- **Admission and verification move to integriq.** The trigger node's `authentication`,
  `verification` and `deliveryId` config is read as today. The signature is checked by
  OpenRegister's `CredentialBrokerHmacInterface::verifyHmac(HmacCheck)`, which stays a generic
  primitive: signature plus stored secret answers a bool. No webhook concept enters the broker.
- **A traffic log.** Every delivery, admitted or refused, becomes one row: time, address token
  (hashed), flow, status answered, refusal reason code, delivery id, body hash and size, duration,
  run id. Never a header value that carries a secret, never a signature, never a credential.
- **Delivery storage and retry.** An admitted delivery is stored before it is queued. A run that
  cannot be started is retried with backoff; an administrator can replay a stored delivery.
- **Queueing and deduplication** move with it: a repeated delivery id answers the first run id
  instead of starting a second run, durable across restarts.
- **Starting the run** goes through a new OpenRegister Kernel contract (see the counterpart
  change). integriq never touches `FlowRunService` directly.
- **A "Webhook traffic" page** in integriq's manifest, with a filter on flow, status and time, a
  detail view and a replay action behind the ADR-023 action `webhooks.replay`.
- **Configuration packages** keep declaring a `openregister.trigger-webhook` node in the flow, with
  the same config. Only the address the ensure pass registers changes. Nothing provider-named is
  added.

## Impact

- New: `lib/Service/WebhookIntake/*`, `lib/Controller/WebhookIntakeController.php`, a traffic log
  schema in integriq's register, a manifest page, two routes.
- Changed: `OpenRegisterWebhookFlows` builds the integriq address instead of OpenRegister's.
- Needs: the OpenRegister Kernel contract `FlowRunStarterInterface` (counterpart change).
- ADRs: 001, 005, 016, 020, 022, 023, 031, 037, 063 (none broken; no provider-specific code,
  procedures stay configuration).
