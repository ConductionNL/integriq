# provider-app-registration

## Why

Plan `integrations-as-flow-configuration` (design D5, gap G-I13). The one-click "GitHub App aanmaken"
on the Koppelingen tab is 20 classes under `lib/Service/GitHubApp/` plus two controllers, named after
one provider. Each step is generic: build a manifest from a template, post it to the provider with a
nonce, exchange the code at a conversion endpoint, mint a broker credential from the answer, send the
browser to install, write the installation into the credential, then mint tokens by a signed JWT
exchange (G-I12). Only the values are GitHub's.

## What changes

- A source MAY carry `configuration.registration`: `manifestTemplate`, `manifestField`,
  `webhookFlow` and `dropWhenWebhookPrivate`, `createUrl`/`orgCreateUrl`/`ownerPattern`,
  `defaultName`/`nameMaxLength`, `conversion {method, url, headers, expect, codePattern}`,
  `credential {provider, name, fieldMap, defaults, required, writeTo}`, `facts`, `requiredFacts` and
  `install {urlTemplate, callbackParam, pattern, credentialField}`. The callback writes `state`
  (credential id, public facts, installed) and a `credentialRef` at `credential.writeTo`.
- Two routes drive any such source: `POST /api/sources/{id}/app-registration/start` (a page that
  auto-posts the manifest, one-hour nonce per user and source) and
  `GET /api/sources/{id}/app-registration/callback` (code exchange and credential, then the
  installation).
- GitHub ships as the `configurations/github-app` template: the manifest, URLs, conversion, field map,
  install step and the `signedJwtExchange` authentication.
- The call engine no longer merges `configuration.registration` into a request.

Nothing is switched yet. The GitHub classes, their routes and the Koppelingen tab stay as they are
until WP7. The tests prove the generic path with the template reproduces them step by step (manifest,
action URL, conversion request, credential fields, install URL, token request).
