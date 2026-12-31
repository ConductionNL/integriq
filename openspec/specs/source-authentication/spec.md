# source-authentication Specification

## Purpose
How a source authenticates its calls, including tokens minted by signing a JWT with a private key and exchanging it at the provider's token endpoint.

## Requirements

### Requirement: A source authenticates by a signed JWT token exchange (REQ-SJA-001)

A source MAY set `configuration.authentication.type` to `signedJwtExchange`. The Twig function
`signedJwtExchangeToken(source)` MUST then sign a JWT with the private key from
`authentication.credential` (the key itself, or the `keyField` of a JSON document, usually a
broker `credentialRef` placeholder), with the configured `claims` rendered over the credential
document plus `iat` and `exp`, and send it to `tokenEndpoint` in a header or a form. It MUST return
the token at `tokenPath` of the answer and hold it in memory until `marginSeconds` before the expiry
at `expiresPath`. The token MUST NOT be stored or logged. The token endpoint MUST pass the token URL
guard. A key that starts with one of `rejectKeyPrefixes`, an unreadable key, an unsupported
algorithm, an answer with another status than `expectStatus` or without a token MUST be refused
with a reason that does not contain the key.

#### Scenario: An installation token is minted once and reused
@e2e exclude covered by PHPUnit with a generated key pair and a mock token endpoint
- **GIVEN** a source whose credential holds an app id, an installation id and a private key
- **WHEN** two calls render `signedJwtExchangeToken(source)` within the token's lifetime
- **THEN** one JWT signed with that key and carrying the app id as `iss` was sent to the installation's token endpoint, and both calls get the same token

#### Scenario: A personal token in place of the key is refused
@e2e exclude covered by PHPUnit
- **GIVEN** `rejectKeyPrefixes` lists `ghp_`
- **WHEN** the credential holds a value starting with `ghp_`
- **THEN** the exchange is refused before any call, without echoing the value
