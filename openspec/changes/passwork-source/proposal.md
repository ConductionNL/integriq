---
kind: code
depends_on: [sources-route-distance-and-rdw-lookup]
---

# Proposal: passwork-source

## Summary

Keepiq syncs Passwork vaults into Keepiq team folders until an organisation cuts over (keepiq change `passwork-sync`). The sync owner's browser does all the decryption. Keepiq asks integriq to call Passwork, so the Passwork API token pair stays in integriq's custody.

integriq's typed connection call (`ConnectionCallRequestedEvent`, REQ-CC-001) almost carries this already. Three pieces are missing:

- Passwork needs an `X-Master-Key-Hash` header on every call. The calling app works out the hash, and the event has no way to pass a header.
- Passwork rotates its session tokens. Each refresh at `POST /api/v1/sessions/refresh` returns a new access and refresh token, and the old refresh token stops working.
- Keepiq must be able to say "never keep a body" for a whole connection, because Passwork answers with item names, logins and URLs in plaintext.

## Why

- Conduction moves its own passwords from Passwork to Keepiq on cloud.conduction.nl, with many vaults and many attachments. Ruben van der Linde decided on 12 Dec 2026 that integriq is the connection layer and the browser decrypts.
- The call engine already keeps bodies out of the call log per call (`withholdBodies`, REQ-OCD-013). A declaration-level switch makes that a property of the connection, so a caller cannot forget it.

## What integriq already has

- `ConnectionCallRequestedEvent` and its listener (`lib/Event/ConnectionCallRequestedEvent.php`, `lib/EventListener/ConnectionCallRequestedListener.php`).
- Per-call `withholdBodies` in the call engine (REQ-OCD-013).
- Credential placeholders in any source field (REQ-SBC-005), and brokered credentials in OpenRegister's credential broker (REQ-SBC-002).
- Token flows for `client_credentials` and `password` grants (`lib/Service/AuthenticationService.php:358`).

## What Changes

- **Declarations**: a connection may set `withholdBodies: true` and `passHeaders` (a list of header names). `connections.schema.json` and `ConnectionDeclarationValidator` both learn the two keys.
- **Connection calls**: the event takes optional `headers`. The listener forwards only the names the declaration lists in `passHeaders`, and never `Authorization`, `Cookie` or `Host`. A call on a `withholdBodies` connection always runs with `withholdBodies`.
- **Passwork session login**: a source authentication type `passwork-session`. It sends `Authorization: Bearer` with the stored access token. On an expired token it refreshes once, writes the new pair back over the same credential, and retries the call.
- **Template**: a `passwork` source template with the base URL, the `passwork-session` login and `X-Response-Format: raw`.

## Capabilities

### New Capabilities

- `passwork-source`

### Modified Capabilities

- `connection-registry`: adds `withholdBodies` and `passHeaders` to a declaration, and how a connection call honours them.

## Impact

- `lib/Settings/connections.schema.json`, `lib/Service/ConnectionDeclarationValidator.php`, `lib/Event/ConnectionCallRequestedEvent.php`, `lib/EventListener/ConnectionCallRequestedListener.php`, `lib/Service/AuthenticationService.php`, the source template seeds.
- The hydra connection-registry design D2 contract gains the two keys, in a companion hydra PR.
- **Risk**: writing a rotated token pair over the same credential needs an in-place write in OpenRegister's credential broker. `OAuth2ConnectionWriter` already overwrites in place for OAuth2, so task 1.1 checks whether a non-OAuth2 credential can use the same path. If it cannot, a small OpenRegister change comes first.
