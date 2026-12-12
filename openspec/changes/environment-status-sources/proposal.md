# environment-status-sources

## Why

Stackiq owns client environment data and integriq feeds it (stackiq change
`environment-status-feed`, Ruben 12 Dec 2026). Integriq does every outbound
call and holds every credential; stackiq ships the flows and mappings. Three
things were missing on integriq's side:

- A way to check that a host answers without the run failing when it does not.
  A source call that gets no answer raises, or under `continue` leaves an error
  state that each flow would have to translate into "down" on its own.
- How long a call took, and when the host's TLS certificate ends. The call log
  measures the first; nothing read the second.
- Source templates for the instances the feed reads: Nextcloud instances run by
  the operator (app password) and Nextcloud instances read without signing in
  (the availability probe, and self-hosted clients by default: coordinator
  decision D-N2, pull of `status.php` and capabilities, nothing installed on the
  client).

## What changes

- A flow node `openconnector.source-probe`. It calls a configured source through
  `openconnector.source-call`, so it inherits source-only targeting, endpoint
  containment, rate limits, the circuit breaker and the call log. Per item it
  writes `up`, `status`, `latencyMs`, `body`, `error`, `certificateValidUntil`
  and `checkedAt`. A source that does not answer is `up: false`, never a failed
  run.
- `openconnector.source-call` adds `latencyMs` to its response, read from the
  call log.
- `PeerCertificateReader` reads the `notAfter` of the certificate a source's own
  host presents, also when the certificate is expired or self-signed.
- Connector templates `nextcloud-instance` (S2) and `nextcloud-public` (S3 and
  the self-hosted pull) in the Store, set `nextcloud`.

## Not in this change

- The flows and mappings that write stackiq environments. Stackiq's
  `environment-status-feed` design names them as stackiq's
  (`lib/Settings/flows/environment-*.json`), so they ship there.
- S1, the Argo platform. Its API shape and token wait on the platform team
  (stackiq design Q4). Nothing ships for it until that answer is in.
- S4, the self-hosted report endpoint. It is stackiq's own endpoint and does not
  pass through integriq.
