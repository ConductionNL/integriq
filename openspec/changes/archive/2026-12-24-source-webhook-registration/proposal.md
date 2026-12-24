# source-webhook-registration

## Why

Plan `integrations-as-flow-configuration` (design D4, gap G-I10) moves the provider syncs to
OpenRegister flows. The sync registers its own webhooks today in provider-named code:
`JiraWebhookRegistration` (one filtered webhook signed with a broker secret, re-registered when the
project list, address or secret changes) and `TempoWebhookRegistration` with `TempoSecretWriter`
(one subscription per event, secrets answered by the provider and written to the broker, refreshed
when the provider inactivates them). Both are the same lifecycle with different values.

## What changes

- `source.configuration.webhook` declares the registration: `flow` (whose webhook trigger address
  is registered), `variables`, `secret`, and `registration` with `create`, `read`, `refresh`,
  `delete` requests (templates), `idPath`/`idPattern`, `perEvent`, `secretFrom` and `fingerprint`.
  The node writes `state` (ids and fingerprint) back. No secret is ever kept there.
- `Service/SourceWebhook/WebhookRegistration`: create when none exists, keep on the same
  fingerprint (refresh when `refresh.when` holds), delete and recreate on a change, delete when
  the source or flow is switched off, the run is a dry run or the caller switches it off.
- Flow node `integriq.source-webhook-ensure` for a daily ensure flow, and `POST
  /api/sources/{id}/webhook` behind a "Register webhook" row action on the Sources list.
- The call engine no longer merges `configuration.webhook` into a request.

The Jira and Tempo registrations stay in place until WP7 deletes them. Their behaviour is ported as
configuration examples in the tests; the real values ship in the configuration packages (WP6).
