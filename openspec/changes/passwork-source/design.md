# Design: passwork-source

## Context

At main `30f4203b9`:

- `lib/Event/ConnectionCallRequestedEvent.php` carries app, connection key, method, path, query, body and correlation id. It has no headers.
- `lib/Settings/connections.schema.json` sets `additionalProperties: false` on a connection, so a new key needs the schema and `ConnectionDeclarationValidator` to agree.
- `lib/Service/AuthenticationService.php:358` knows `client_credentials` and `password` grants against a `tokenUrl`.
- OpenRegister `lib/Service/Credential/OAuth2ConnectionWriter.php` overwrites a credential in place on re-authorisation.

Passwork 7, read from `passwork-europe/passwork-python` `modules/api_client.py`:

- Every call sends `Authorization: Bearer <accessToken>` and `X-Master-Key-Hash`.
- An expired token comes back as a token-expired answer. The client then calls `POST /api/v1/sessions/refresh` with `Authorization: Bearer <old accessToken>`, the `X-Master-Key-Hash`, and the refresh token. It stores the new `accessToken` and `refreshToken` and repeats the call once.
- With `X-Response-Format: raw` the API answers plain JSON instead of base64-wrapped JSON.

## Decisions

### D1: Headers are opt-in per connection

A declaration lists in `passHeaders` the headers an app may send. The listener drops every other header, and always drops `Authorization`, `Proxy-Authorization`, `Cookie` and `Host`, so an app cannot override the credential. Keepiq declares `passHeaders: ["X-Master-Key-Hash"]`.

### D2: `withholdBodies` on the declaration wins

A connection declared with `withholdBodies: true` makes every call on it run with `withholdBodies`, whatever the caller passes. REQ-OCD-013 already says nothing can switch the option off. The health probe of REQ-CONN-005 also withholds bodies on such a connection.

### D3: `passwork-session` refreshes once and writes back in place

The new authentication type reads the access and refresh token from one brokered credential. On a token-expired answer it refreshes once. It writes the new pair over the same credential id before it retries. A failed write fails the call with `error` and keeps the old pair. A second expiry in one call is not refreshed again.

Sources keep pointing at one credential id, which is why the write happens in place and no new credential is minted.

### D4: The template carries no secret

The `passwork` template sets `location` from a credential placeholder, the `passwork-session` login, and the header `X-Response-Format: raw`. The administrator fills in the base URL and the token pair through Add integration (REQ-CONN-007).

## Risks / Trade-offs

- **The broker's in-place write.** See the proposal. Task 1.1 settles it first.
- **A refresh race.** Two calls can expire at the same moment. The second refresh then uses a refresh token the first one already spent. The type takes a per-credential lock around refresh and re-reads the credential after it gets the lock.
