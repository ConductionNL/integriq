# source-entity-reader

## Why

The Jira/Tempo package keeps a `webhooksActive` setting that an admin sets by hand after the
webhooks are registered, so a poll can skip itself while webhooks deliver. That setting mirrors
state the source already holds (`configuration.webhook.state`) and goes stale when the webhook is
removed. OpenRegister's `openregister.entity-read` step lets a flow read another app's entity
through a reader the app registers on `RegisterFlowEntityReadersEvent`.

## What changes

- Integriq registers a reader for `integriq.source`. It answers a source's identity, whether it is
  enabled, its status, last call and sync, its circuit breaker state, and its webhook state:
  whether a webhook is configured, whether it is registered, the provider ids and the flow.
- The reader never answers a secret, a credential reference, the request configuration or the
  webhook fingerprint (a hash over the secret).

The package flows move from `settings.webhooksActive` to the entity-read step once OpenRegister
ships it.
