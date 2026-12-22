# e-Boekhouden to shillinq (read-only), work in progress

Design: `openspec/changes/eboekhouden-shillinq-package/`. Not importable yet: the generic
pull listener (task 1b), the mappings and the flows are still to be built. The source's
`session-login` authentication (D3, REQ-SLG-001) is built: the engine logs in through the
declared `POST /v1/session`, after the read-only guard has let that call through. There is deliberately no `integriq-configuration.json` yet.

## Read-only is a hard requirement

The token for this package opens Conduction's LIVE administration. A single write changes
real books. So:

- The source ships with `readOnly: true` and declares only `POST /v1/session` and
  `DELETE /v1/session`. The call engine refuses every other non-GET call before it is
  built, whatever a flow, a synchronization or the call configuration asks
  (integriq#5018, requirement REQ-ROG-001). Never turn `readOnly` off.
- Use the token only on an integriq that has that guard (check the source page shows
  Read-only, or that `readOnly` is in the source schema).
- The token lives only in the credential broker of Ruben's local Nextcloud, as the
  organisation credential `eboekhouden-api-token` (provider `generic-apikey`, allowedApps
  integriq). It is never pasted in a chat, a repository or a cloud environment.

## Order

1. integriq#5018, the read-only guard, merged after the coordinator read its code.
2. This package, merged after the Jira/GitHub programme PRs (lane `iafc-merge-train`).
3. The first live read on the laptop only, after Ruben's go.
