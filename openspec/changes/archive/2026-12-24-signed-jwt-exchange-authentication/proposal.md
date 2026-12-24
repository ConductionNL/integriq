# signed-jwt-exchange-authentication

## Why

Plan `integrations-as-flow-configuration` (design D2, D3 gap G-I12, D5 step 7) moves the provider
syncs to OpenRegister flows over plain sources. A GitHub App installation token is minted today by
`GitHubAppTokenProvider`, a class named after one provider. Google service accounts and the
Salesforce JWT bearer grant use the same pattern: sign a JWT with a private key, send it to a token
endpoint, use the token until it expires. A source could not express that.

## What changes

- A source authentication type `signedJwtExchange`, used through the Twig function
  `signedJwtExchangeToken(source)` like `oauthToken(source)` and `jwtToken(source)`.
- Configurable claims (templates over the credential document), algorithm (RS256, RS384, RS512),
  the key field of a broker credential, the token endpoint, the assertion placement (header or
  form), the token and expiry paths in the answer, the expected status and the renewal margin.
- The token is held in memory until the margin before it expires and never stored or logged.
- The token endpoint passes the existing token URL guard (https only, no private or metadata hosts).
- `rejectKeyPrefixes` refuses a personal token pasted in place of the key, as configuration.

`GitHubAppTokenProvider` stays in place until WP7 deletes it. The GitHub values ship as
configuration in the `github-app` template (WP5 task 5.3) and the GitHub package (WP6).
