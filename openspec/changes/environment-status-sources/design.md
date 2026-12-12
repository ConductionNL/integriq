# Design: environment-status-sources

## The probe delegates the call

`SourceProbeNode` builds a source-call configuration (`GET`, the step's source
and endpoint, `onError: continue`, output under an internal key) and runs
`SourceCallNode` with it. The run context's step policy is set to `continue`
for that call only, because the context outranks the config in
`FlowNodeSupport::onErrorPolicy()`. The probe then turns each item into a
result:

| Call outcome | `up` | `status` | `latencyMs` | `error` |
| --- | --- | --- | --- | --- |
| 2xx | true | the status | from the call log | null |
| non-2xx (for example 503 in maintenance) | false | the status | null | the call's message |
| transport failure (DNS, refused, TLS) | false | null | null | the call's message |

The internal call key and, for a down item, the error state are removed from
the item. A source that cannot be resolved, or an endpoint that escapes the
source, still fails the step: those are configuration errors, not findings.

## The certificate is read from the source's own host

The certificate end is read once per source per step, from the host and port
of the source's `location`, the same base URL `CallService` already allows.
The handshake does not verify the chain, so an expired or self-signed
certificate still reports its end date. Nothing is sent over the connection.
`certificate: false` switches the read off. A location that is not https has
no certificate end.

## Templates

| Template | Auth | Used by |
| --- | --- | --- |
| `nextcloud-instance` | basic, app password of a dedicated admin account via `credentialRef` | S2 inventory: `status.php`, OCS app list and per-app versions, serverinfo |
| `nextcloud-public` | none | S3 probe of `status.php` and the certificate; the self-hosted pull of `status.php` and `/ocs/v2.php/cloud/capabilities` |

Templates are Store cards; a source exists only after an administrator
instantiates one. They never carry a credential.

## Intervals

The intervals are stackiq's (its flows carry the cron): inventory every 60
minutes, probe every 5 minutes, self-hosted pull daily. Integriq sets none.
