---
status: done
---

# authorization-jwt Specification

## Purpose
Authorizes inbound API requests against Integriq endpoints using consumer-registered credentials. It verifies JWT bearer tokens against a consumer's registered public key and algorithm, supports HTTP Basic, OAuth-session, and API-key authorization schemes, maps a successful caller to a Nextcloud user session, and injects CORS response headers with a credentials guard for cross-origin callers.


## Requirements

### Requirement: JWT Bearer authorization with consumer-registered public keys (REQ-001)

`authorizeJwt(string $authorization)` MUST extract the JWT from the `Bearer ` prefix,
unserialize it via JWS compact serialization, and verify the signature using a JWK
built from the issuer consumer's `authorizationConfiguration.publicKey` /
`authorizationConfiguration.algorithm`. The issuer (`iss` claim) MUST be resolved by
querying the integriq `consumer` schema in OR via `ObjectService::findAll`.
Supported algorithms are HS256/HS384/HS512 (HMAC), RS256/RS384/RS512 (PKCS#1), and
PS256/PS384/PS512 (PSS). On every failure path the method MUST throw
`AuthenticationException` with a non-empty `message` and a `details` array that names
the failure mode (no issuer, issuer not found, header algorithm rejected, signature
mismatch, token expired). On success the method MUST set the Nextcloud user session
to the consumer's configured `userId`.

#### Scenario: a valid JWT issued by a registered consumer logs the user in
@e2e exclude a PHP service call (authorizeJwt sets the consumer's userId as session user on a valid JWT) with no screen of its own; asserted by PHPUnit

- **GIVEN** the consumer `acme-co` is registered in OR with a matching public key and
  algorithm
- **AND** a caller presents `Authorization: Bearer <valid-JWT-signed-by-acme-co>` with
  a non-empty `iat` and an `exp` in the future
- **WHEN** `authorizeJwt(...)` runs
- **THEN** the JWS signature SHALL verify against the consumer's JWK
- **AND** the consumer's `authorizationConfiguration.userId` SHALL be set as the
  `IUserSession` current user

#### Scenario: a JWT signed by an unregistered issuer is rejected
@e2e exclude a PHP service call (authorizeJwt throws AuthenticationException 'The issuer was not found' for an unknown iss) with no screen of its own; covered by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeHmacSecretTest.php::testAnUnknownIssuerIsStillRefusedByOpenRegister` (phpunit)

- **GIVEN** the JWT's `iss` claim does not match any registered consumer
- **WHEN** `authorizeJwt(...)` runs
- **THEN** the method SHALL throw `AuthenticationException` with
  `message = "The issuer was not found"`
- **AND** the user session SHALL NOT be mutated

#### Scenario: a JWT with an unsupported algorithm is rejected
@e2e exclude a PHP service call (checkHeaders rejects an algorithm outside HMAC/PKCS1/PSS) with no screen of its own; asserted by PHPUnit

- **GIVEN** the JWT header carries an algorithm not in the union of
  `HMAC_ALGORITHMS` / `PKCS1_ALGORITHMS` / `PSS_ALGORITHMS`
- **WHEN** `authorizeJwt(...)` calls `checkHeaders`
- **THEN** `AuthenticationException` SHALL be thrown with
  `message = "The token could not be validated"` and a `details.reason` echoing the
  underlying `InvalidHeaderException` message

#### Scenario: an expired token is rejected
@e2e exclude a PHP service call (validatePayload throws 'The token has expired' on a past exp) with no screen of its own; asserted by PHPUnit

- **GIVEN** a JWT with `exp` in the past (or with no `exp` but an `iat` more than one
  hour ago)
- **WHEN** `validatePayload($payload)` runs
- **THEN** `AuthenticationException` SHALL be thrown with
  `message = "The token has expired"` and `details` including `iat`, `exp`, and
  `time checked`

#### Notes

- The HMAC `AlgorithmManager` instance lists `HS256` twice and never instantiates
  `HS512` (line 227-235). Tokens signed with `HS512` will fail verification even though
  `HS512` is documented as supported via `HMAC_ALGORITHMS`. Observed-but-suspicious;
  flagged.
- `getJWK` writes RSA/PSS public keys to `/var/tmp/publickey-<microtime><pid>` so the
  jose library's `createFromKeyFile` can read them, then `unlink`s. On race conditions
  or a crash before `unlink`, public-key bytes leak to a world-readable directory.
  Observed; flagged.
- `findIssuer` returns the **first** consumer match without checking for ambiguity.
  Two consumers with the same `name` would silently authorize against the first hit.

### Requirement: HTTP Basic authorization (REQ-002)

`authorizeBasic(string $header, array $users, array $groups)` MUST extract
`<base64(user:password)>` from the `Basic ` prefix, base64-decode it, split on the
first `:`, and call `IUserManager::checkPassword`. On success the method MUST set the
Nextcloud user session to the resolved user. On failure (`checkPassword` returns
`false`) the method MUST throw `AuthenticationException` with
`message = "Invalid username or password"`. The `$users` and `$groups` arguments are
accepted but **not enforced** — the user/group membership gate is commented out in
the implementation (see Notes).

#### Scenario: a correct username + password sets the session user
@e2e exclude covered in part by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeDelegationTest.php::testBasicAndOAuthAreHandedOnAsGiven` (phpunit); integriq hands the header and the allow-lists to OpenRegister as given and resolves no consumer; the session user is set by OpenRegister, which that test does not drive; a PHP service call with no screen of its own

- **GIVEN** `Authorization: Basic <base64("alice:correctpw")>` and `alice` exists in
  Nextcloud with that password
- **WHEN** `authorizeBasic(...)` runs
- **THEN** `IUserSession::setUser($alice)` SHALL be called
- **AND** no exception SHALL be thrown

#### Scenario: an unknown user or wrong password is rejected
@e2e exclude covered in part by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeDelegationTest.php::testBasicAndOAuthRefusalsAreTranslated` (phpunit); OpenRegister's refusal comes back as integriq's AuthenticationException with the same message and details; the password check itself is OpenRegister's; a PHP service call with no screen of its own

- **GIVEN** `IUserManager::checkPassword` returns `false`
- **WHEN** `authorizeBasic(...)` runs
- **THEN** `AuthenticationException` SHALL be thrown with
  `message = "Invalid username or password"`

#### Notes

- The `$users` + `$groups` membership-gate block is commented out as a `@TODO` waiting
  on frontend support for users/group selection. Currently any authenticated Nextcloud
  user passes this check regardless of the rule's allow-list. Observed-but-suspicious;
  flagged.
- The method does not validate that the header actually starts with `Basic ` — a
  malformed header would still be `substr`-stripped of 6 bytes and base64-decoded,
  producing garbage rather than a clean error.

### Requirement: OAuth bearer authorization via existing session (REQ-003)

`authorizeOAuth(string $header, array $users, array $groups)` MUST verify that the
header starts with the literal string `Bearer` and that the current Nextcloud session
is already logged in (`IUserSession::isLoggedIn() === true`). On either failure the
method MUST throw `AuthenticationException`. On success the method does NOT mutate the
session — it relies on the caller having already authenticated via the standard
Nextcloud OAuth2 flow before reaching this rule.

#### Scenario: an OAuth-authenticated session passes
@e2e exclude covered in part by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeDelegationTest.php::testBasicAndOAuthAreHandedOnAsGiven` (phpunit); integriq hands the Bearer header and the allow-lists to OpenRegister as given; the session check is OpenRegister's; a PHP service call with no screen of its own

- **GIVEN** the Nextcloud user is logged in via the OAuth2 app and the request carries
  `Authorization: Bearer <token>`
- **WHEN** `authorizeOAuth(...)` runs
- **THEN** the method SHALL return `void` without exception
- **AND** SHALL NOT modify the user session

#### Scenario: a request without an active OAuth session is rejected
@e2e exclude covered in part by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeDelegationTest.php::testBasicAndOAuthRefusalsAreTranslated` (phpunit); OpenRegister's refusal comes back as integriq's AuthenticationException with the same message and details; the session check is OpenRegister's; a PHP service call with no screen of its own

- **GIVEN** the Nextcloud session is not logged in
- **WHEN** `authorizeOAuth(...)` runs with a `Bearer` header
- **THEN** `AuthenticationException` SHALL be thrown with
  `message = "Not authorized"` and a `details.reason` mentioning expiry or invalid
  token

#### Scenario: a non-Bearer authorization scheme is rejected
@e2e exclude covered in part by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeDelegationTest.php::testBasicAndOAuthRefusalsAreTranslated` (phpunit); a refusal from OpenRegister for the header comes back with its message and details unchanged; the scheme check is OpenRegister's; a PHP service call with no screen of its own

- **GIVEN** the header is `Authorization: Basic …` (or any prefix other than
  `Bearer`)
- **WHEN** `authorizeOAuth(...)` runs
- **THEN** `AuthenticationException` SHALL be thrown with
  `message = "Invalid method"`

#### Notes

- The `str_starts_with($header, 'Bearer')` check is prefix-only (no trailing space) and
  accepts both `Bearer foo` and `Bearertoken-with-no-space`. Observed; flagged.
- The `$users` and `$groups` membership-gate block is commented out as a `@TODO` here
  too, matching REQ-002.

### Requirement: API key authorization via header-to-uid map (REQ-004)

`authorizeApiKey(string $header, array $keys)` MUST treat the header value as an
exact lookup key into the `$keys` map; the map's values are Nextcloud uids. On a
successful lookup the method MUST set the Nextcloud session to the resolved user. On
a missing key or a uid that does not resolve to an `IUser`, the method MUST throw
`AuthenticationException` with `message = "Invalid API key"`.

#### Scenario: a configured API key sets the session user
@e2e exclude covered by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeApiKeyTest.php::testRuleInlineKeyStillMatches` (phpunit); a rule key resolves to its uid, the user is made the active user (`setVolatileActiveUser`) and no consumer is resolved; a PHP service call with no screen of its own

- **GIVEN** `$keys = ['key-abc' => 'alice']` and the header is `key-abc`
- **WHEN** `authorizeApiKey('key-abc', $keys)` runs
- **THEN** `IUserSession::setUser($alice)` SHALL be called
- **AND** no exception SHALL be thrown

#### Scenario: an unknown key is rejected
@e2e exclude covered by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeApiKeyTest.php::testWrongApiKeyIsRejected` and `::testMissingApiKeyIsRejected` (phpunit); 'Invalid API key', no session user and no resolved consumer; a PHP service call with no screen of its own

- **GIVEN** the header is not present as a key in `$keys`
- **WHEN** `authorizeApiKey(...)` runs
- **THEN** `AuthenticationException` SHALL be thrown with
  `message = "Invalid API key"`

#### Scenario: a known key mapped to a deleted user is rejected
@e2e exclude covered by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeApiKeyTest.php::testKnownKeyMappedToDeletedUserIsRejected` (phpunit); 'Invalid API key' and no session user when the mapped uid no longer exists; a PHP service call with no screen of its own

- **GIVEN** `$keys = ['key-zoe' => 'zoe-deleted']` and Nextcloud no longer has user
  `zoe-deleted`
- **WHEN** `authorizeApiKey('key-zoe', $keys)` runs
- **THEN** `IUserManager::get('zoe-deleted')` SHALL return `null`
- **AND** the method SHALL throw `AuthenticationException` with
  `message = "Invalid API key"`

#### Notes

- The header is used as the **key** (not the value), so the rule's `$keys` map must be
  configured as `{api-key-string => uid}`, not the other way around. This is observed
  behaviour and matches how the rule pipeline supplies the array.

### Requirement: CORS response header injection with credentials guard (REQ-005)

`corsAfterController(IRequest $request, Response $response)` MUST act as a controller
after-middleware. When the request carries an `HTTP_ORIGIN` header, the method MUST
(a) iterate the response headers, (b) throw `SecurityException` if any header is
`Access-Control-Allow-Credentials: true` (case-insensitive name + value), and (c) add
`Access-Control-Allow-Origin: <request origin>` to the response. When the request
does not carry `HTTP_ORIGIN`, the response MUST be returned unchanged.

#### Scenario: a cross-origin request gets its origin echoed back
@e2e exclude covered in part by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeDelegationTest.php::testCorsIsOpenRegistersResponse` (phpunit); integriq returns OpenRegister's response unchanged; the header rule is OpenRegister's, which that test does not drive; a response-header rule with no screen of its own

- **GIVEN** the request carries `Origin: https://app.example.test`
- **AND** the response does NOT include `Access-Control-Allow-Credentials: true`
- **WHEN** `corsAfterController(...)` runs
- **THEN** the response SHALL include
  `Access-Control-Allow-Origin: https://app.example.test`

#### Scenario: a response asserting Allow-Credentials trips the CSRF guard
@e2e exclude a security property (corsAfterController throws SecurityException on Allow-Credentials true) with no screen of its own; asserted by PHPUnit

- **GIVEN** the request carries `Origin: …` AND the response already includes
  `Access-Control-Allow-Credentials: true`
- **WHEN** `corsAfterController(...)` runs
- **THEN** `SecurityException` SHALL be thrown with a message naming CSRF as the
  reason
- **AND** the response SHALL NOT have an `Access-Control-Allow-Origin` header added

#### Scenario: a same-origin request is a no-op
@e2e exclude a response-header rule (corsAfterController leaves a request without HTTP_ORIGIN unchanged) with no screen of its own; asserted by PHPUnit

- **GIVEN** the request does NOT carry `HTTP_ORIGIN`
- **WHEN** `corsAfterController(...)` runs
- **THEN** the response SHALL be returned unchanged

#### Notes

- The method echoes any request `Origin` value back as-is — there is no allow-list of
  acceptable origins. This is wide open by design (integriq is meant to be reached
  cross-origin), but operators relying on origin filtering need to add an upstream
  gate. Observed-but-suspicious; flagged.
- The `$users` parameter on the controller-style middleware does not exist here — CORS
  is unauthenticated. That is correct per CORS semantics.

### Requirement: integriq consumers are checked by OpenRegister (REQ-006)

Integriq MUST verify inbound JWT, Basic, OAuth, API-key and Nextcloud-session credentials by calling OpenRegister's public AuthorizationService entry points, and MUST NOT verify a signature, password or key with code of its own. For JWT and consumer API keys it MUST pass a consumer source that reads integriq's `consumer` schema objects, so integriq keeps its schema and its data. After a check that resolved a consumer, the endpoint runtime MUST receive that consumer's object, so rate limits, quotas, consumer scope and call logs key on the same consumer as before. Every refusal MUST reach the caller as integriq's AuthenticationException and become a 401.

#### Scenario: a token signed with the consumer's key gets in
- GIVEN integriq consumers `hs-consumer` (HS256 secret), `rs-consumer` (RS256 public key) and `ps-consumer` (PS256 public key), each acting as user `alice`
- WHEN a caller presents a token signed with the matching key on an endpoint with a `jwt` or `jwt-zgw` authentication rule
- THEN the call passes, `alice` acts for the request and the runtime's resolved consumer is that consumer's object
- @e2e exclude token verification has no browser surface; covered by PHPUnit InboundCredentialCallersTest

#### Scenario: a token for the wrong consumer is refused
@e2e exclude an HTTP contract (401 'The issuer was not found' or 'The token could not be validated' on an endpoint jwt rule) with no screen of its own; asserted by PHPUnit
- GIVEN the same consumers
- WHEN the token names an issuer that is no consumer, is signed with another key, or carries a header algorithm other than the consumer's
- THEN the endpoint answers 401 with "The issuer was not found" or "The token could not be validated" and nobody acts for the request

#### Scenario: a reused jti and a future iat are refused
@e2e exclude an HTTP contract (401 on a replayed jti or a future iat on an endpoint jwt rule) with no screen of its own; asserted by PHPUnit
- GIVEN a token with jti `once-only` that was accepted once
- WHEN it is presented again, or a token is issued an hour in the future
- THEN the endpoint answers 401 with "The token has already been used (jti replay)" or "The token has an invalid issue time"

#### Scenario: a consumer API key resolves its consumer
@e2e exclude an HTTP contract (an apikey rule resolves the consumer by its key, 401 'Invalid API key' otherwise) with no screen of its own; covered by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeApiKeyTest.php::testValidConsumerApiKeyAuthenticatesAndResolvesConsumer` and `::testWrongApiKeyIsRejected` (phpunit)
- GIVEN consumer `key-consumer` of authorizationType `apiKey`
- WHEN a caller presents its key on an `apikey` rule with no rule-inline keys
- THEN the call passes as that consumer, and a wrong key is refused with "Invalid API key"

### Requirement: integriq keeps its token lifetime cap (REQ-007)

Integriq MUST refuse a token whose `exp` lies more than 3600 seconds after its `iat`, on the endpoint runtime and on the LTI timing check, after OpenRegister accepted the token. A refusal MUST leave neither the consumer's user acting nor a resolved consumer. A lifetime of exactly 3600 seconds MUST pass.

#### Scenario: a two-hour token is refused
@e2e exclude an HTTP contract (401 when exp exceeds iat by more than 3600 seconds on a jwt rule) with no screen of its own; covered by `tests/Unit/Service/Consumer/OpenRegisterCredentialBridgeDelegationTest.php::testALongLivedJwtDropsTheActingUser` and `::testAPayloadValidForMoreThanAnHourIsRefused` (phpunit)
- GIVEN a token signed correctly for `hs-consumer`, `rs-consumer` or `ps-consumer` with `exp = iat + 7200`
- WHEN it is presented on a `jwt` rule
- THEN the endpoint answers 401 with "The token lifetime exceeds the maximum allowed duration", nobody acts for the request and no consumer is resolved

#### Scenario: the LTI timing check keeps the cap
@e2e exclude a PHP service call (LtiLaunchService::validateTiming throws LtiValidationException 401 on a two-hour token) with no screen of its own; asserted by PHPUnit
- GIVEN an LTI launch payload with `exp = iat + 7200`
- WHEN `LtiLaunchService::validateTiming()` runs
- THEN it throws LtiValidationException 401 with the same message

### Requirement: an OpenRegister without the public checks is refused (REQ-008)

On an OpenRegister that lacks the ConsumerSource interface or any of the public entry points, every inbound credential check MUST be refused with "Inbound authentication is unavailable" and a reason that says to update OpenRegister. Integriq MUST NOT fall back to a check of its own and MUST NOT call OpenRegister's protected methods.

#### Scenario: an OpenRegister from before #4361
@e2e exclude a compatibility rule (every inbound credential check refused on an OpenRegister without the public checks) with no screen of its own; asserted by PHPUnit
- GIVEN an OpenRegister whose AuthorizationService has the checks protected and no ConsumerSource interface
- WHEN any of the JWT, API-key, Basic, OAuth, Nextcloud-session or payload checks is called
- THEN each is refused with integriq's AuthenticationException, nobody acts for the request and no consumer is resolved

### Requirement: An endpoint can require a client certificate (REQ-CRED-004)

Integriq MUST offer an `mtls` authentication type on an endpoint rule. It MUST read the client certificate the web server verified, and from a forwarding header only when the request comes from a configured trusted proxy. A call MUST pass only when the certificate matches a pinned client certificate credential of a consumer allowed on the endpoint.

#### Scenario: a municipality's system calls with its PKIoverheid certificate
- GIVEN a consumer with a client certificate credential pinned to an issuing CA and a subject with OIN 00000001234567890000
- WHEN that system calls an endpoint of type `mtls` with the certificate verified by the web server
- THEN the call passes as that consumer, and the call log shows the OIN
- @e2e exclude TLS client authentication cannot be driven from the browser test; covered by PHPUnit with fixture certificates

#### Scenario: a forged header from outside is ignored
@e2e exclude a security property (X-SSL-Client-Cert from an untrusted proxy ignored, 401 on an mtls endpoint) with no screen of its own; asserted by PHPUnit
- GIVEN a request from an address that is not a trusted proxy
- WHEN it carries an `X-SSL-Client-Cert` header
- THEN integriq ignores the header and answers 401

### Requirement: An endpoint accepts any one of several login methods (REQ-CRED-005)

Integriq MUST let an endpoint's authentication rule list several methods under `anyOf`. A call MUST pass when any one listed method passes. When none passes, the 401 MUST give each method's reason.

#### Scenario: old and new partners share an endpoint
@e2e exclude an HTTP contract (an anyOf rule passes on apikey or jwt, 401 naming both reasons otherwise) with no screen of its own; asserted by PHPUnit
- GIVEN an endpoint whose rule lists `apikey` and `jwt` under `anyOf`
- WHEN one partner calls with an API key and another with a JWT
- THEN both calls pass, and a call with neither gets 401 naming both reasons

### Requirement: A consumer token is checked against its issuer's JWKS (REQ-TOKV-001)

Integriq MUST verify a consumer's JWT against the keys published at the consumer's configured JWKS address when the consumer's key source is `jwks`. It MUST cache the key set, MUST refetch at most once per configured interval when a token names an unknown `kid`, and MUST refuse a token whose header algorithm differs from the key's algorithm or is an HMAC algorithm.

#### Scenario: a consumer rotates its signing key without calling us
- GIVEN a consumer with key source `jwks` and a JWKS address that now publishes a new key
- WHEN the consumer calls a protected endpoint with a token signed by the new key
- THEN integriq fetches the key set once, finds the new `kid` and the call passes
- @e2e exclude token verification has no browser surface; covered by PHPUnit and Newman

#### Scenario: an HMAC token against a published key set is refused
@e2e exclude an HTTP contract (401 naming the algorithm for an HS256 token against a jwks consumer) with no screen of its own; asserted by Newman
- GIVEN a consumer with key source `jwks`
- WHEN a caller presents a token with header `alg` HS256
- THEN the endpoint answers 401 and the reason names the algorithm

### Requirement: A consumer can accept tokens from an outside OpenID Connect provider (REQ-TOKV-002)

Integriq MUST let an administrator set a consumer's key source to `oidc` with an issuer URL and an audience. It MUST read the provider's discovery document, MUST take the JWKS address and the issuer string from it, and MUST refuse a token whose `iss` or `aud` does not match or that lacks a configured required claim.

#### Scenario: an administrator connects a Keycloak realm
@e2e exclude covered by `tests/Unit/Service/Consumer/ConsumerKeySourceJwtTest.php::testAnOidcConsumerChecksTheAudience` (phpunit); a consumer configured with key source `oidc`, the realm's issuer URL and audience `integriq` (the configuration the consumer editor saves) reads the realm's discovery document and key set, lets a token with audience `integriq` through and refuses one with another audience, which the endpoint answers as unauthenticated (401)
- GIVEN an administrator on the consumers page
- WHEN they set key source to OpenID Connect, enter the realm's issuer URL and audience `integriq`, and save
- THEN a token from that realm with audience `integriq` passes, and one with another audience gets 401

### Requirement: Integriq issues client credentials tokens to consumers (REQ-TOKV-003)

Integriq MUST serve an OAuth 2.0 token endpoint for the `client_credentials` grant. A consumer with a client secret MUST receive a signed JWT carrying its uuid as subject and its granted scopes. The signing key MUST be held in OpenRegister's credential broker and referenced by `credentialRef`. The public key MUST be published as a JWKS, and integriq MUST accept its own tokens on protected endpoints.

#### Scenario: a partner system gets a token and calls an endpoint
@e2e exclude an HTTP contract (POST /api/oauth/token client_credentials returns a five-minute JWT accepted on a scoped endpoint) with no screen of its own; asserted by Newman
- GIVEN a consumer with a client secret and scope `zaken:read`
- WHEN the partner posts `grant_type=client_credentials` with its id and secret to `/api/oauth/token`
- THEN it receives a JWT that expires in five minutes, and a call with that token to an endpoint requiring `zaken:read` passes

#### Scenario: the signing key never appears on an object
@e2e exclude a security property (no private key material in any integriq object read over the OpenRegister object API) with no screen of its own; asserted by Newman
- GIVEN the token issuer has a signing key
- WHEN any integriq object is read over the OpenRegister object API
- THEN no private key material appears in the response

### Requirement: A protected endpoint publishes where to get a token (REQ-TOKV-004)

Integriq MUST serve RFC 9728 protected-resource metadata for every endpoint whose authentication requires a token, naming the authorization servers it accepts and the scopes it supports. A 401 from such an endpoint MUST carry a `WWW-Authenticate` header whose `resource_metadata` parameter points to that document.

#### Scenario: a client discovers the token endpoint from a 401
- GIVEN an endpoint that requires a token
- WHEN a client calls it without one
- THEN the answer is 401 with `WWW-Authenticate: Bearer resource_metadata="..."`, and that URL returns the issuer and the supported scopes
- @e2e exclude no browser surface; covered by Newman

### Requirement: A consumer without a usable user is named to the administrator (REQ-009)

Integriq SHALL name, in the administration overview, every consumer (register `integriq`, schema `consumer`) that has no Nextcloud user, an unknown user or a disabled user. A credentialed call acts as its consumer's user (REQ-006); a consumer without one reads OpenRegister as nobody, and reads nothing once OpenRegister requires a signed-in caller for a schema without its own rule (openregister change `rbac-default-authenticated`). The check SHALL warn, never refuse a call.

#### Scenario: Every consumer has an enabled user
- GIVEN the consumer "Zaaksysteem" acts as the enabled user "zs-bot"
- WHEN the administrator opens the administration overview
- THEN the check "Integriq: API consumers" passes
- @e2e exclude covered by `tests/Unit/SetupCheck/ConsumerUserCheckTest.php::testEveryConsumerWithAnEnabledUserPasses` (phpunit); a setup check has no integriq page

#### Scenario: A consumer without a usable user is named
- GIVEN a consumer "Zonder" with no user and a consumer "Uit" whose user is disabled
- WHEN the administrator opens the administration overview
- THEN the check warns, naming "Zonder" and "Uit", and says to link an enabled user to each
- @e2e exclude covered by `tests/Unit/SetupCheck/ConsumerUserCheckTest.php::testEachConsumerWithoutAUsableUserIsNamed` (phpunit); a setup check has no integriq page

#### Scenario: OpenRegister cannot be asked for the consumers
- GIVEN the consumers cannot be read
- WHEN the check runs
- THEN it warns that the consumers could not be read, never passes
- @e2e exclude covered by `tests/Unit/SetupCheck/ConsumerUserCheckTest.php::testConsumersThatCannotBeReadWarn` (phpunit); a setup check has no integriq page


### Requirement: An anonymous protocol path acts with the app's authority (REQ-010)

A route that answers a caller without a Nextcloud user, and authenticates that caller through its own protocol (a ZGW notification's abonnement token, an EUDI wallet's pre-authorized code or access token, an EUDI consumer key, an endpoint an administrator published as `isPublic`), SHALL read and write integriq's own protocol state in OpenRegister with the app's authority (`_rbac: false`), not as the anonymous caller. Such a path SHALL keep working when OpenRegister requires a signed-in caller for a schema without its own rule (openregister change `rbac-default-authenticated`). A signed webhook keeps running as its connection's account (REQ-CM-020), and a credentialed call keeps acting as its consumer's user (REQ-006); neither changes here.

#### Scenario: A ZGW notification arrives for an abonnement
@e2e exclude covered in part by `tests/Unit/Security/AnonymousProtocolPathsActWithAppAuthorityTest.php::testTheOpenRegisterCallDoesNotDependOnAnAnonymousCaller` (phpunit), data set "ZGW callback finds its abonnement": the lookup passes `_rbac: false`; the callback itself is not driven, and the change is not exercised against an OpenRegister that refuses anonymous callers
- GIVEN an abonnement on the schema `notificaties_abonnement`, which has no authorization rule
- WHEN the notification service calls back with the abonnement's token and no Nextcloud user
- THEN integriq finds the abonnement with the app's authority and handles the notification

#### Scenario: A wallet collects a credential
@e2e exclude covered in part by `tests/Unit/Security/AnonymousProtocolPathsActWithAppAuthorityTest.php::testTheOpenRegisterCallDoesNotDependOnAnAnonymousCaller` (phpunit), the "wallet ..." and "status list ..." data sets: every offer, session and status-list write goes through the helper that passes `_rbac: false`; the wallet exchange itself is not driven
- GIVEN an offer and an issuance session on `eudi_credential_offer` and `eudi_issuance_session`, which have no authorization rule
- WHEN a wallet resolves the offer, exchanges its code and collects the credential, with no Nextcloud user
- THEN each write of the offer, the session and the status list runs with the app's authority

#### Scenario: An anonymous caller reads a public endpoint
@e2e exclude an HTTP contract (an anonymous GET on an isPublic endpoint resolves its product with the app's authority, keeping deprecation headers and the call log) with no screen of its own; asserted by Newman
- GIVEN an endpoint published with `isPublic: true` that belongs to an API product
- WHEN a caller without a credential reads it
- THEN integriq finds the endpoint's product and its GET endpoints with the app's authority, so the deprecation headers and the call log still apply

### Requirement: A public endpoint on a schema without a read rule is named to the administrator (REQ-011)

Integriq SHALL name, in the administration overview, every endpoint published with `isPublic: true` and `targetType: register/schema` whose target schema has no authorization of its own and whose register names no `read` rule either (or whose schema's authorization names no `read`). Callers without a credential read such a schema under OpenRegister's default, and read nothing once OpenRegister requires a signed-in caller for a schema without its own rule (openregister change `rbac-default-authenticated`). The check SHALL warn, never refuse a call, and SHALL NOT mark any schema itself: marking a schema public is the operator's decision.

#### Scenario: Every public endpoint serves a schema with a read rule
- GIVEN the public endpoint "Raadsinformatie" serves a schema with `read: ["public"]`, and "ORI" serves a schema without a rule in a register with `read: ["authenticated", "public"]`
- WHEN the administrator opens the administration overview
- THEN the check "Integriq: public endpoints" passes
- @e2e exclude covered by `tests/Unit/SetupCheck/PublicEndpointSchemaCheckTest.php::testAPublicEndpointOnASchemaWithAPublicReadRulePasses` and `::testTheRegistersReadRuleCountsWhenTheSchemaHasNone` (phpunit); a setup check has no integriq page

#### Scenario: A public endpoint on a schema without a read rule is named
- GIVEN the public endpoint "Open" serves a schema without authorization in a register without authorization
- WHEN the administrator opens the administration overview
- THEN the check warns, naming "Open", and says to give the schema or its register a read rule for the group public
- @e2e exclude covered by `tests/Unit/SetupCheck/PublicEndpointSchemaCheckTest.php::testEachPublicEndpointThatReadsUnderTheDefaultIsNamed` (phpunit); a setup check has no integriq page

#### Scenario: OpenRegister cannot be asked for the endpoints
- GIVEN the endpoints cannot be read
- WHEN the check runs
- THEN it warns that the endpoints could not be read, never passes
- @e2e exclude covered by `tests/Unit/SetupCheck/PublicEndpointSchemaCheckTest.php::testEndpointsThatCannotBeReadWarn` (phpunit); a setup check has no integriq page
