---
status: done
---

# authentication-twig Specification

## Purpose
Fetches and mints outbound authentication tokens for configured sources and exposes them to source-configuration templates. It supports OAuth client-credentials and password grants, JWT minting across HS/RS/PS algorithms (including JWT-bearer client assertions), and the Decos non-standard token flow, then surfaces tokens and mapping helpers (encoding, mapping execution, source calls, file lookup, slug) as Twig functions for direct injection into templated request headers.

@e2e exclude backend authentication service (OAuth token fetch + Twig config rendering, no browser UI) — covered by PHPUnit
## Requirements
### Requirement: OAuth Client Credentials and Password token fetch (REQ-001)

`AuthenticationService::fetchOAuthTokens(array $configuration)` MUST require
`grant_type` and `tokenUrl` on the input; absence of either MUST throw
`BadRequestException`. It MUST dispatch to `createClientCredentialConfig` (when
`grant_type === 'client_credentials'`) or `createPasswordConfig` (when
`grant_type === 'password'`); any other value MUST throw `BadRequestException` with
message `Grant type not supported`. Each builder MUST verify all REQUIRED_PARAMETERS_*
fields are present (else `BadRequestException` listing the missing keys). For both
builders, when `configuration.authentication === 'body'` the credentials MUST be sent
in `form_params`; when `'basic_auth'` they MUST be sent via Guzzle's `auth` option as
`[client_id, client_secret]` (client_credentials) or `[username, password]` (password).
The Client Credentials builder MUST additionally support a JWT-bearer client assertion
when `configuration.client_assertion_type === 'urn:ietf:params:oauth:client-assertion-type:jwt-bearer'`
by minting an inline JWT via `fetchJWTToken(algorithm=PS256, secret=private_key,
x5t=x5t, payload=payload)` and attaching it as `client_assertion` in `form_params`.
After dispatch the method MUST decode the JSON response and return either
`$result[$configuration['tokenLocation']]` if a token location is configured, or
`$result['access_token']` as the default.

#### Scenario: client_credentials with basic_auth attaches credentials to Guzzle auth

- **GIVEN** `configuration = {grant_type: 'client_credentials', scope: 'x',
  authentication: 'basic_auth', client_id: 'cid', client_secret: 'sec', tokenUrl: '...'}`
- **WHEN** `fetchOAuthTokens(...)` runs
- **THEN** the Guzzle POST options SHALL include `auth: ['cid', 'sec']`
- **AND** `form_params` SHALL contain only `grant_type` and `scope`
- @e2e exclude covered by `tests/Unit/Service/AuthenticationServiceCoverageTest.php::testClientCredentialsWithBasicAuthUseTheAuthorizationHeader` (phpunit): the token request is sent with a Basic Authorization header for `client-1:s3cret` and a form holding only `grant_type` and `scope`; backend behaviour with no browser surface

#### Scenario: missing grant_type throws BadRequestException

- **GIVEN** `configuration = {tokenUrl: 'https://idp/token'}` (no `grant_type`)
- **WHEN** `fetchOAuthTokens(...)` runs
- **THEN** `BadRequestException` SHALL be thrown with message
  `"Grant type not set, cannot request token"`
- @e2e exclude covered by `tests/Unit/Service/AuthenticationServiceTokenRequestTest.php::testFetchOAuthTokensRefuses` (phpunit), whose `no grant type` case throws with `Grant type not set, cannot request token`; backend behaviour with no browser surface

#### Notes

- The two builder methods do NOT validate that the credentials they extract are
  non-empty strings. An empty `client_secret` would be accepted and propagated to
  the IdP, surfacing as a 401 from the upstream rather than a clear local error.
  Observed.

### Requirement: JWT token minting with HS/RS/PS algorithms (REQ-002)

`AuthenticationService::fetchJWTToken(array $configuration)` MUST require `payload`,
`secret`, and `algorithm` (else `BadRequestException`). It MUST render the payload
through Twig (`getJWTPayload`) and sign it. HS256/HS384/HS512 tokens MUST be signed
by `HmacJwt::sign` as an HMAC over the raw secret, whatever its length: ZGW servers
such as Open Zaak accept client secrets shorter than RFC 7518's minimum, and
web-token refuses those ("Invalid key length."), so a source holding one failed at
its first call. An empty HMAC secret MUST be refused (`BadRequestException`). The
minimum stays on inbound verification (`OpenRegisterCredentialBridge`). RS256/RS384/
RS512/PS256 tokens MUST build a JWK via `getJWK` → `getRSJWK` and sign via
`generateJWT`. The signed JWT MUST be returned in compact serialisation format. When
`configuration.x5t` is supplied, it MUST be attached as the JWT header `x5t`.
PS384/PS512 are NOT supported.

`getRSJWK(array $configuration)` MUST materialise the base64-decoded RSA private key
to a temp file via `tempnam(sys_get_temp_dir(), 'oc_privatekey_')` — never to a
fixed, predictable path — and MUST `chmod` the file to `0600` both immediately after
`tempnam()` allocates it and again after the key bytes are written, so the private
key is never readable to other local users on a shared host, and the exposure window
between file creation and the permission being asserted is empty. The method MUST
read the key via `JWKFactory::createFromKeyFile($filename, ...)` inside a `try`
block whose `finally` clause unconditionally removes the temp file (guarded by a
`file_exists` check) — cleanup MUST run whether `createFromKeyFile` succeeds,
throws, or the process is otherwise interrupted before returning, so a signing
failure can never leave private key bytes on disk indefinitely. If `tempnam()`
itself fails (returns `false`), the method MUST throw rather than silently falling
back to a lower-safety path.

<!-- Previous behavior: getRSJWK wrote the base64-decoded private key to a fixed,
     predictable path of shape /var/tmp/privatekey-<microtime><pid> with
     default-umask permissions (often world-readable on shared hosting). There was
     no try/finally around JWKFactory::createFromKeyFile — on a crash, exception, or
     concurrent worker race in the same microsecond, private key bytes could leak to
     /var/tmp indefinitely, readable by any local user. See #1012(a) and the
     equivalent pattern in AuthorizationService::getJWK (authorization-jwt#REQ-001). -->

#### Scenario: a valid PS256 configuration mints a compact-serialised JWT

- **GIVEN** `configuration = {payload: '{"sub":"x"}', secret: <base64 RSA priv key>,
  algorithm: 'PS256'}`
- **WHEN** `fetchJWTToken(...)` runs
- **THEN** the JWT payload SHALL be Twig-rendered then JSON-decoded
- **AND** an RS private-key JWK SHALL be built from the secret
- **AND** a compact-serialised JWS SHALL be returned
- @e2e exclude covered by `tests/Unit/Service/AuthenticationServiceJwtTest.php::testAPs256TokenIsAnRsaPssSignedCompactJws` (phpunit); backend behaviour with no browser surface

#### Scenario: a ZGW client secret shorter than 32 bytes still signs

- **GIVEN** `configuration = {payload: '{"client_id":"integriq"}', secret: 'short-zgw-secret',
  algorithm: 'HS256'}`
- **WHEN** `fetchJWTToken(...)` runs
- **THEN** a compact-serialised JWS SHALL be returned whose signature is
  HMAC-SHA256 over the signing input with the raw secret
- **AND** an empty secret SHALL throw `BadRequestException`
- @e2e exclude covered by `tests/Unit/Service/AuthenticationServiceJwtTest.php::testAShortHs256SecretStillSigns` (phpunit), which checks the HMAC-SHA256 signature with the raw short secret, and `testAnEmptyHmacSecretIsRefused` (phpunit) for the empty secret; backend behaviour with no browser surface

#### Scenario: an unsupported algorithm throws

- **GIVEN** `configuration.algorithm = 'PS384'`
- **WHEN** `getJWK(...)` runs
- **THEN** `BadRequestException` SHALL be thrown with message
  `"Algorithm not supported by key generator"`
- @e2e exclude covered by `tests/Unit/Service/AuthenticationServiceJwtTest.php::testAnUnknownAlgorithmIsRefused` (phpunit); an algorithm the key generator does not know (the test uses ES256) throws `Algorithm not supported by key generator`; backend behaviour with no browser surface

#### Scenario: the private-key temp file is created with 0600 permissions and an unpredictable name

- **GIVEN** `configuration = {payload: '{"sub":"x"}', secret: <base64 RSA priv key>, algorithm: 'RS256'}`
- **WHEN** `getRSJWK(configuration)` runs
- **THEN** the temp file used to hold the decoded private key SHALL be created via
  `tempnam()` under the system temp directory (not a fixed `/var/tmp/privatekey-*`
  path)
- **AND** the file's permission mode SHALL be `0600` at the moment its contents are
  written
- @e2e exclude covered by `tests/Unit/Service/AuthenticationServiceTest.php::testGetRSJWKTempFileHasMode0600AndUnpredictableName` (phpunit); backend behaviour with no browser surface

#### Scenario: the private-key temp file is removed even when key parsing fails

- **GIVEN** `configuration.secret` is a base64 string that does NOT decode to a
  valid RSA private key
- **WHEN** `getRSJWK(configuration)` runs and `JWKFactory::createFromKeyFile` throws
- **THEN** the exception SHALL propagate to the caller
- **AND** the temp file created for the (invalid) key material SHALL NOT remain on
  disk after the method returns/throws
- @e2e exclude covered by `tests/Unit/Service/AuthenticationServiceTest.php::testGetRSJWKRemovesTempFileWhenKeyParsingFails` (phpunit); backend behaviour with no browser surface

#### Notes

- **Medium severity**: `getHSJWK` builds the symmetric key as
  `rtrim(base64_encode(addslashes($configuration['secret'])), '=')`. `addslashes`
  before base64-encoding is unusual — if the secret contains `'`, `"`, `\`, or NUL,
  the JWK key bytes will not match what a peer signing with the raw secret
  produces. Observed; flagged. Out of scope for `secret-hygiene` (functional
  correctness bug, not a secret-exposure issue — the symmetric secret is never
  written to disk or logged).
- **Medium severity**: `generateJWT` catches its own `Exception` and **returns the
  exception message as the JWT string**. Downstream code (`fetchOAuthTokens`,
  `AuthenticationRuntime::jwtToken`) takes that string as if it were a valid token
  and sends it. A signing failure surfaces as an authentication 401, not as a clear
  error. Observed; flagged. Out of scope for `secret-hygiene` (functional
  correctness bug, not a secret-exposure issue).
- `getJWTPayload` Twig-renders the payload before JSON-decoding, which carries a
  template-injection risk when the payload template comes from caller-controlled
  per-source configuration. Observed; out of scope for `secret-hygiene` — this is
  an injection surface (SSTI-adjacent), not a secret-handling gap, and is grouped
  with the deferred SSRF/SSTI/XXE wave (#1004/#962/#960) per the proposal's Out of
  Scope section.

### Requirement: Decos non-standard OAuth token fetch (REQ-003)

`AuthenticationService::fetchDecosToken(array $configuration)` MUST read `tokenUrl`
and `tokenLocation` from the configuration, refuse an unsafe `tokenUrl`, then POST the
configuration without `tokenUrl` (and so still holding `tokenLocation`) as a JSON body
to `tokenUrl`. The response MUST be JSON-decoded; the token MUST be returned from
`$result[$tokenLocation]` when `tokenLocation` is set, else from `$result['token']`.

#### Scenario: Decos token fetch returns the field named by tokenLocation

- **GIVEN** `configuration = {tokenUrl: '...', tokenLocation: 'access', username: '...', password: '...'}`
- **WHEN** `fetchDecosToken(...)` runs
- **THEN** a POST SHALL be issued to `tokenUrl` with the rest of the configuration as JSON body
- **AND** the method SHALL return `$response['access']`
- @e2e exclude covered by no test yet: `fetchDecosToken` builds its own Guzzle `Client`, so no unit test can answer the POST without a network; `tests/Unit/Twig/AuthenticationRuntimeTest.php` only mocks it. The story that adds a seam and the test is integriq#5600.

#### Notes

- `fetchDecosToken` posts the **entire remaining configuration** (including
  `tokenLocation`) as the JSON body, not just credentials. Sources whose `auth`
  block contains unrelated config keys leak those keys to the Decos endpoint.
  Observed.
- A configuration without a `tokenLocation` key does not reach the `token` default
  cleanly: `$configuration['tokenLocation']` is read without a default, so PHP raises an
  undefined-key warning before the `$result['token']` fallback runs. The default `token`
  return this requirement used to promise is therefore not a supported path today.
  Observed 28 Dec 2026 (integriq#5545).

### Requirement: Twig authentication runtime — token injection into sources (REQ-004)

`AuthenticationRuntime` MUST expose three Twig functions — `oauthToken(source)`,
`decosToken(source)`, `jwtToken(source)` — each of which extracts
`$source['configuration']['authentication']` (via Adbar Dot for dotted keys) and
forwards it to the matching `AuthenticationService::fetch*` method. The return value
of each function is the token string, ready for direct injection into a templated
header (e.g. `Authorization: Bearer {{ oauthToken(source) }}`).

#### Scenario: jwtToken function returns the result of fetchJWTToken

- **GIVEN** a source with `configuration.authentication = {algorithm: 'HS256',
  secret: 'abc', payload: '{"sub": "x"}'}`
- **WHEN** a Twig template invokes `{{ jwtToken(source) }}`
- **THEN** the runtime SHALL call `AuthenticationService::fetchJWTToken($authConfig)`
- **AND** SHALL return the signed JWT string
- @e2e exclude covered by `tests/Unit/Twig/AuthenticationRuntimeTest.php::testJwtTokenPassesTheAuthenticationBlock` (phpunit); backend behaviour with no browser surface

#### Notes

- The three runtime methods are thin Adbar-Dot adapters with no error handling — any
  exception from the service propagates to the Twig template evaluation, which
  becomes a `LoaderError`/`SyntaxError` at the call site. Observed.

### Requirement: Twig mapping runtime — encoding, mapping execution, file lookup, slug (REQ-005)

`MappingRuntime` MUST expose nine Twig helpers used by source-configuration
templates and by the mapping engine:

- `b64enc(string)` → `base64_encode`
- `b64dec(string)` → `base64_decode`
- `json_decode(string)` → `json_decode($input, associative=true)`
- `generateUuid()` → `Symfony\Component\Uid\Uuid::v4()`
- `createSlug(string)` → lowercase + space/underscore-to-hyphen + non-`[a-z0-9-]`
  removal + collapse-multi-hyphen + trim-leading-trailing-hyphen
- `callSource(sourceId, endpoint, method='GET', config=[], decode=true)` →
  resolves the source via OR `find`, strips any `source.location` prefix from
  `endpoint`, calls `CallService::call(...)`, returns `response.body` from the
  resulting CallLog (or empty string when absent)
- `executeMapping(mapping, input, list=false)` → accepts `\OCA\OpenRegister\Db\Mapping`
  / array / string / int; hydrates an array or resolves a string/int via OR `find`;
  delegates to `MappingService::executeMapping`
- `getFileContents(fileId, objectId)` → finds the object as the caller, resolves its
  files via `FileService`, and returns the contents of the file whose Nextcloud file id
  is `fileId` (or `null` when the object is not found or holds no file with that id)
- `getFiles(objectId)` → returns the formatted file metadata list for the object via
  `FileService::getFiles` + `formatFile`

#### Scenario: createSlug normalises a mixed-case underscored title

- **GIVEN** `createSlug('Hello_World 2026!')`
- **WHEN** the helper runs
- **THEN** the result SHALL be `'hello-world-2026'`
- @e2e exclude covered by `tests/Unit/Twig/MappingRuntimeTest.php::testCreateSlug` (phpunit); backend behaviour with no browser surface

#### Scenario: callSource strips the source location prefix from the endpoint

- **GIVEN** a source with `location = 'https://api.example.test/v1'` AND a Twig
  call `callSource(sourceId, 'https://api.example.test/v1/things', 'GET')`
- **WHEN** `callSource(...)` runs
- **THEN** the effective endpoint passed to `CallService::call` SHALL be `'/things'`
- @e2e exclude covered by `tests/Unit/Twig/MappingRuntimeTest.php::testCallSourceStripsTheLocationAndReturnsTheBody` (phpunit); backend behaviour with no browser surface

#### Scenario: getFileContents returns the contents of the file with that id

- **GIVEN** an object with a file whose Nextcloud file id is 12
- **WHEN** a mapping calls `getFileContents(12, $objectId)`
- **THEN** the helper SHALL return that file's contents
- **AND** it SHALL return `null` when the object is not found or holds no file with that id

A Nextcloud file id is unique, so two matches cannot occur; the code returns the first match.
- @e2e exclude covered by `tests/Unit/Twig/MappingRuntimeTest.php::testGetFileContentsOfAnObjectThatIsNotFoundIsNull` and `tests/Unit/Twig/MappingRuntimeTest.php::testGetFileContentsReturnsTheMatchingFile` and `tests/Unit/Twig/MappingRuntimeTest.php::testGetFileContentsWithoutAMatchingFileIsNull` (phpunit); backend behaviour with no browser surface

#### Notes

- `executeMapping` accepts caller-supplied arrays and hydrates them directly into a
  `Mapping` entity (line 151-155). If the array comes from caller-controlled input
  (e.g., a request body that flows into a Twig template), the caller can hydrate
  arbitrary fields onto a Mapping object. Observed; flagged.
- `callSource` returns the response body as a string by default but the `$decode`
  parameter is accepted and never used. Observed; flagged.
- `createSlug` regex permits only ASCII; non-ASCII characters (umlauts, accents,
  Cyrillic, etc.) are silently stripped. Observed.

