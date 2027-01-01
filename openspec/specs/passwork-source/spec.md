# passwork-source Specification

## Purpose
Integriq lets a source log in to Passwork with a session and ships a Passwork source template, so a Passwork vault can feed the sources list without a release.

## Requirements

### Requirement: A source can log in with a Passwork session (REQ-PWK-001)

integriq MUST offer the source authentication type `passwork-session`: it reads an access token and a refresh token from one brokered credential and sends `Authorization: Bearer <accessToken>`. On a token-expired answer it MUST refresh once, write the new pair over the same credential id and repeat the call once. Refreshes on one credential MUST run one at a time, each re-reading the credential first.

#### Scenario: An expired token is renewed and the call succeeds
@e2e exclude a server-side call with no screen of its own; covered by PHPUnit with a mocked Passwork
- **GIVEN** a `passwork` source whose stored access token has expired
- **WHEN** Keepiq calls `GET /api/v1/vaults`
- **THEN** integriq refreshes, stores the new pair under the same credential id and returns the vault list
- **AND** the refresh is `POST /api/v1/sessions/refresh` carrying the old access token, the refresh token and the passed `X-Master-Key-Hash`
- **AND** the next call uses the new access token without a refresh

#### Scenario: A failed write keeps the old pair and fails closed
@e2e exclude a server-side call with no screen of its own; covered by PHPUnit with a failing broker
- **GIVEN** a refresh that succeeds while the broker refuses the write
- **WHEN** the call runs
- **THEN** the answer is `error` naming the credential write, the call is not repeated, and the stored pair is unchanged

#### Scenario: Two calls expire together
@e2e exclude a concurrency rule with no screen of its own; covered by PHPUnit with two interleaved calls
- **GIVEN** two calls on one credential that both meet an expired token
- **WHEN** both refresh
- **THEN** Passwork sees one refresh, and both calls succeed with the new pair

### Requirement: integriq ships a Passwork source template (REQ-PWK-002)

integriq MUST seed a `passwork` source template with a credential placeholder for the base URL, the `passwork-session` login and the header `X-Response-Format: raw`. It MUST hold no token, URL or other value of any organisation. Add integration (REQ-CONN-007) MUST offer it for a connection with key `passwork`.

#### Scenario: An administrator links Keepiq's Passwork connection
@e2e tests/e2e/passwork-source.spec.ts
- **GIVEN** Keepiq declares `passwork` and no source is linked
- **WHEN** an administrator chooses Add integration, picks the Passwork template and enters the base URL and the token pair
- **THEN** the source is linked, the probe calls `GET /api/v1/vaults` without keeping a body, and the row reads configured
- @e2e tests/e2e/passwork-source.spec.ts
