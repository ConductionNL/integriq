# Sources

## Overview

A **Source** is a configured connection to an external system. Sources are the foundation of all outbound communication in Integriq. Every API call made through a synchronization, endpoint proxy, or job references a Source for its base URL, authentication, and connection defaults.

## Source Types

| Type | Description | Use Case |
|------|-------------|----------|
| `json` | REST/JSON API | Most modern REST APIs |
| `xml` | REST/XML API | XML-over-HTTP services |
| `soap` | SOAP web service | Legacy government SOAP APIs (StUF, etc.) |
| `ftp` | FTP/SFTP server | File-based integrations |

## Authentication Methods

Sources support multiple authentication strategies, configured in the source's
**`configuration.authentication`** object.

> [!WARNING]
> **`authenticationConfig` is vestigial — do not use it.** Earlier versions of this page
> told you to put OAuth/JWT/Basic credentials in a top-level `authenticationConfig`
> field. **No code reads it.** The Twig runtime moved to `configuration.authentication`
> in November 2024 and the docs were never updated, so any credential placed in
> `authenticationConfig` is simply inert — the call goes out unauthenticated.
> Put credentials in `configuration.authentication` (or, better, use a
> [brokered `credentialRef`](#brokered-credentials-credentialref--recommended)).
>
> If your instance still holds data there, audit it — key names only, never values:
>
> ```bash
> occ integriq:authentication-config
> ```
>
> and then, once you have reviewed what it reports, delete it:
>
> ```bash
> occ integriq:authentication-config --remove-authentication-config
> ```
>
> See [ocon#232](https://github.com/ConductionNL/integriq/issues/232).

### Brokered Credentials (`credentialRef`) — recommended

Instead of embedding an API key or client secret in the source, reference a credential held by the **OpenRegister credential broker**. The secret stays in the broker's vault; Integriq never holds it — every call is dispatched in-process through the broker, which enforces its guard chain (credential owner → `allowedApps` → provider allow-rules → host-lock) and injects the secret server-side.

Set `configuration.authentication` to **exactly** one of:

```json
{
  "authentication": {
    "credentialRef": { "credentialId": "00000000-0000-0000-0000-000000000000" }
  }
}
```

```json
{
  "authentication": {
    "credentialRef": { "credentialName": "doffin-subscription" }
  }
}
```

`credentialId` (the credential's UUID) is the primary form; `credentialName` is a convenience resolved at call time against the acting user's credentials — it must match **exactly one** credential, otherwise the call fails with a 409 config error naming the match count (never a guess).

**Hard rules (each violation is a synthetic 409 config-error CallLog; the request is never sent):**

- Any sibling field next to `credentialRef` under `authentication` (e.g. `client_secret`) is **forbidden** — embedded secrets are never merged or dispatched for a brokered source.
- Setting both `credentialId` and `credentialName`, or an empty value, is rejected.
- Not supported in v1: SOAP sources, asynchronous dispatch, and `cert`/`ssl_key` client-certificate config alongside `credentialRef`.
- If the broker is unavailable (openregister disabled or too old) or the credential no longer exists, the call **soft-fails** with an actionable 409 — there is **no fallback** to embedded secrets.

**Operator recipe:**

1. Create the credential in OpenRegister's credential broker (provider, secret, owner). Note its UUID.
2. Add `integriq` to the credential's `allowedApps`. A broker refusal is logged as a 403 CallLog with this exact hint.

   > Until release 0.4.58 integriq presented itself to the broker under its old
   > id `openconnector`. On upgrade, the repair step
   > `AllowIntegriqOnBrokeredCredentials` adds `integriq` to every credential
   > that allowed `openconnector`, and keeps the old id in the list. The
   > constant is `BrokeredCallServiceInterface::APP_ID`.

3. Make sure the provider catalogue entry allows the methods + paths your source calls (allow-rules) — the provider's `baseUrl` host is the **sole** authority for where the call goes; the source `location` only documents it and supplies the request path.
4. Replace the source's embedded auth fields with the `credentialRef` block shown above (remove ALL other keys under `authentication`).
5. Test the source: a 200/upstream status means the brokered path works; a 403 CallLog names the broker refusal; a 409 CallLog names the config problem.

**Background jobs — owner-pinning policy:** cron-driven synchronizations run without a user session. Integriq then **pins the acting user to the credential's `owner`** — read from the OpenRegister credential metadata object **at call time**, never cached, guessed, or configured — and passes it via the broker's acting-user parameter (requires an OpenRegister version that supports it; older brokers make sessionless brokered calls fail with an explanatory 409). The acting user substitutes **only** the session identity: the broker still enforces `allowedApps`, allow-rules, and host-lock against it. Owner-pinning is the deliberate default because it is deterministic and auditable — a background sync always acts as exactly the human who owns the secret.

**Sessionless failure modes** (each fails **closed** — a background call never proceeds as no-one or as an administrator):

| Situation | CallLog | Message theme |
|-----------|---------|---------------|
| Broker too old (no acting-user parameter) | 409 | Upgrade OpenRegister, or run from a user session |
| Credential has no `owner` recorded | 409 | Corrupt credential — re-assign the owner |
| Owner account no longer exists (deleted) | 409 | Cannot act as a deleted user — re-assign or remove the source |
| Owner account is disabled | 409 | Cannot act as a disabled user — re-enable or re-assign |
| Secret not yet migrated to Doriath | 403 | Sign in once as the owner to trigger the one-time vault→Doriath migration, then re-run |

The **un-migrated-secret** case is subtle: OpenRegister's lazy vault→Doriath secret migration only runs in a **user-session** context (the legacy vault is session-scoped). A background (sessionless) read of a secret that has never been read interactively therefore fails closed inside the broker. Because the broker's refusal message is deliberately opaque (secret hygiene — see below), Integriq cannot tell this apart from an `allowedApps`/allow-rule refusal, so the **sessionless 403** always carries the additional, actionable migration hint (distinct from the owner-gone / owner-disabled 409s above). The fix is a one-time interactive read: sign in as the owner (or open the credential in OpenRegister), then re-run the sync.

**Secret hygiene & trust boundary:** the secret value never appears in source configuration, sync logs, CallLogs, or error messages — with brokering it never enters the Integriq process at all. The OpenRegister broker is the trust boundary: it resolves and injects the secret server-side and returns only `{status, headers, body}`. Its **refusal reason is logged inside OpenRegister and never crosses the boundary** — the exception Integriq catches is a single opaque "Request not permitted", which is why the 403 guidance covers the likely fixes for its context rather than naming the exact guard. Integriq's own owner-pin refusals are logged with the **guard name + owner uid + credential id only** — never any secret material.

### App-side injection (`credentialRef` placeholder) — for arbitrary / self-hosted hosts {#app-side-injection}

The brokered proxy above is **host-locked**: it only works for a provider in OpenRegister's immutable catalogue (Mollie, KVK, GitHub, …), whose `baseUrl` pins where every call may go. That is deliberately the strongest option — the secret is *zero-knowledge* (it never enters the Integriq process). But it cannot cover a Source that points at an **arbitrary or self-hosted host** — a municipality's own API, an on-prem ZGW registry, a customer's staging server — because those hosts can't be host-locked from a file shipped with OpenRegister.

App-side injection closes that gap **without storing the secret in the Source schema**. Instead of the whole call being proxied, **any leaf value under `configuration.authentication` may be a placeholder** of the shape `{ "credentialRef": { … } }`. At call time Integriq resolves each placeholder from the vault (through the broker) and substitutes the plaintext **in place**, so every normal auth mechanism — API-key header, HTTP Basic, OAuth token exchange, JWT signing — runs unchanged against a hydrated config.

The vault credential must use one of OpenRegister's **generic, inject-only providers** (they carry no `baseUrl` and no allow-rules, so they can *only* be injected app-side — never proxied):

| Provider | Secret it holds | Non-secret scaffolding you keep in the Source |
|---|---|---|
| `generic-apikey` | the bare API key | the header name / template |
| `generic-bearer` | the bearer token | — |
| `generic-basic` | the **password** | the `username` (not sensitive) |
| `generic-oauth2` | the OAuth2 `client_secret` | `client_id`, token URL, scope |
| `generic-jwt` | the JWT signing secret | claims, algorithm |

Example — an API key injected into a header, with the key held in the vault:

```json
{
  "authentication": {
    "type": "apikey",
    "apikey": { "credentialRef": { "credentialId": "00000000-0000-0000-0000-000000000000" } }
  },
  "headers": {
    "Authorization": "Bearer {{ source.configuration.authentication.apikey }}"
  }
}
```

At call time `authentication.apikey` becomes the vault secret, so the `Authorization` header renders with the real key. Only the **secret leaf** is a placeholder; the non-secret scaffolding (`type`, `client_id`, `username`, `tokenUrl`, header name, …) stays in the config as plain values.

**How it differs from the proxy (top-level `credentialRef`):**

| | Brokered proxy | App-side injection |
|---|---|---|
| Config shape | `authentication.credentialRef` (the **whole** auth block) | a `credentialRef` **nested** at a secret's own position |
| Provider | host-locked catalogue entry (Mollie, KVK, …) | a `generic-*` inject-only provider |
| Where the call goes | provider `baseUrl` (host-locked) | the Source's own `location` |
| Secret exposure | zero-knowledge — never enters Integriq | resolved into the Integriq process, then injected |
| Broker guards | owner → allowedApps → allow-rules → host-lock | owner → allowedApps (no host-lock — there is no fixed host) |
| Use it for | catalogued SaaS | arbitrary / self-hosted hosts |

**Hard rules (each a synthetic 409 config-error CallLog; the request is never sent):**

- The referenced credential **must** use a `generic-*` inject-only provider. Referencing a host-locked *proxy* credential in a placeholder is refused — its secret is zero-knowledge and never leaves OpenRegister (use a top-level `credentialRef` proxy for those instead).
- Requires an OpenRegister version that ships `CredentialBrokerService::resolveInjectable()`; an older broker fails closed with an upgrade hint.
- The broker still enforces credential **owner** and **allowedApps** (add `integriq` to `allowedApps`). Background jobs use the same owner-pinning policy as the proxy path.

**Operator recipe:**

1. Create a credential in OpenRegister's credential broker with a **`generic-*`** provider matching your auth scheme (e.g. `generic-apikey`), the secret, and `owner`. Note its UUID.
2. Add `integriq` to the credential's `allowedApps`.
3. In the Source's `configuration.authentication`, replace the secret value with a `{ "credentialRef": { "credentialId": "<uuid>" } }` placeholder, keeping the non-secret scaffolding around it.
4. Test the source: a 2xx/upstream status means injection worked; a 409 CallLog names the config problem (wrong provider kind, missing credential, broker too old).

Because the injected secret ends up exactly where an embedded one would, the same CallLog redaction covers it — the win is that the **Source schema stores only a reference**, never the secret.

### One credential configures the whole source (`credentialRef.field`) {#credential-fields}

Most of a source's configuration differs per implementation without being secret: the base URL, a client id, a tenant. Standardise the source once, send the provider or client one keepiq secret request, and let every per-implementation value come from the credential it fills.

A placeholder may name the field it reads with `field`: `url`, `login`, `key`, or any field a secret request filled. Without `field` it reads `key`, the secret itself.

```json
{
  "location": "",
  "configuration": {
    "location": { "credentialRef": { "credentialId": "00000000-0000-0000-0000-000000000000", "field": "url" } },
    "headers": { "X-Tenant": { "credentialRef": { "credentialId": "00000000-0000-0000-0000-000000000000", "field": "tenant" } } },
    "authentication": {
      "client_id": { "credentialRef": { "credentialId": "00000000-0000-0000-0000-000000000000", "field": "login" } },
      "secret": { "credentialRef": { "credentialId": "00000000-0000-0000-0000-000000000000" } }
    }
  }
}
```

- `configuration.location` as a placeholder supplies the base URL; the source's own `location` may then stay empty. The egress guard still checks the final URL.
- Outside `authentication`, `cert` and `ssl_key`, only a **readable** field may be placed (the store marks `url` and the like as readable). Those values may appear in the call log, so a misconfigured source stays diagnosable. A secret field there is refused with a 409 config error.
- The credential is read once per call and never cached across calls, so a rotated value is used by the next call.
- Needs an OpenRegister whose credential broker reads fields (`resolveInjectableFields`, openregister#4009); an older broker fails closed with a 409 that says so.

### API Key

Set a static value directly in the `headers` or `query` fields of the source:

```json
{
  "headers": {
    "Authorization": "Bearer my-static-api-key"
  }
}
```

### OAuth 2.0

Use a Twig expression in the Authorization header. Integriq resolves the token automatically:

```
Bearer {{ oauthToken(source) }}
```

Supported grant types:

| Grant Type | Required Fields |
|------------|----------------|
| `client_credentials` | `grant_type`, `scope`, `tokenUrl`, `authentication`, `client_id`, `client_secret` |
| `password` | `grant_type`, `scope`, `tokenUrl`, `username`, `password` |

These fields live under `configuration.authentication` — `oauthToken(source)` reads
`source.configuration.authentication`, **not** `authenticationConfig`:

```json
{
  "configuration": {
    "authentication": {
      "grant_type": "client_credentials",
      "scope": "api",
      "authentication": "body",
      "tokenUrl": "https://example.com/oauth/token",
      "client_id": "my-client",
      "client_secret": "my-secret"
    }
  }
}
```

### JWT Bearer

Generate a signed JWT automatically:

```
Bearer {{ jwToken(source) }}
```

Required `configuration.authentication` fields: `payload`, `secret`, `algorithm` (e.g. `HS256`, `RS256`, `PS256`).

### Signed JWT exchange

Some providers hand out short-lived access tokens in exchange for a JWT you sign with a private key: an app installation token, a service account, a JWT bearer grant. Set `configuration.authentication.type` to `signedJwtExchange` and send the token with:

```
Bearer {{ signedJwtExchangeToken(source) }}
```

The key stays in the credential broker. Put a `credentialRef` placeholder under `authentication.credential`. The credential may hold the PEM key on its own, or a JSON document with the key in one field and other values (an app id, an installation id) beside it.

| Field | Meaning |
|---|---|
| `credential` | The key, or a JSON document holding it. Usually `{"credentialRef": {"credentialId": "<uuid>"}}`. |
| `keyField` | The field of the document that holds the key. Default `privateKey`. |
| `algorithm` | `RS256` (default), `RS384` or `RS512`. |
| `claims` | The claims to sign. Text values are templates over `credential` (the document without the key). `iat` and `exp` are added. |
| `issuedAtSkewSeconds`, `lifetimeSeconds` | `iat` is now minus the skew (default 60), `exp` is now plus the lifetime (default 540). |
| `tokenEndpoint` | The https address the JWT is sent to, a template over `credential`. |
| `tokenMethod`, `tokenHeaders` | Default `POST`, no extra headers. |
| `assertion` | `{"in": "header"}` sends `Authorization: Bearer <jwt>` (default). `{"in": "form", "field": "assertion", "form": {...}}` posts it in a form. |
| `tokenPath`, `expiresPath` | Where the answer holds the token (default `access_token`) and its expiry (default `expires_in`). The expiry may be a date, a Unix time or a number of seconds. |
| `expectStatus` | The status the endpoint answers on success. Any 2xx when absent. |
| `marginSeconds` | A token is renewed this many seconds before it expires. Default 60. |
| `rejectKeyPrefixes` | Values the key must not start with, so a personal token pasted in its place is refused. |

The token is held in memory until it nearly expires. It is never stored or logged. The token endpoint passes the same address checks as an OAuth token URL.

### Create and connect a provider app

Some providers let an administrator create an app from a manifest with one click: integriq posts the manifest, the provider creates the app and hands back its keys once. A source describes that under `configuration.registration`, and two routes drive it for any provider:

- `POST /api/sources/{id}/app-registration/start` answers a page that posts the manifest to the provider, with a nonce that is valid for one hour.
- `GET /api/sources/{id}/app-registration/callback` is where the provider sends the browser back. After the app is created it exchanges the code, stores the keys in one broker credential and sends you on to install the app. After the installation it records the installation on that credential.

| Field | Meaning |
|---|---|
| `manifestTemplate` | The manifest. Text values are templates over `name`, `homepage`, `callbackUrl` and `webhookUrl`. |
| `webhookFlow`, `dropWhenWebhookPrivate` | The flow whose webhook address is `webhookUrl`, and the manifest keys left out when the provider cannot reach it. |
| `createUrl`, `orgCreateUrl`, `ownerPattern` | Where a personal or an organisation's app is created, over `state` and `organization`. |
| `ownerCheck` | Optional. Before an organisation's app is created, a public lookup asks whether the typed name is an organisation: `url` (a template over `organization`), `field`, `equals` (the value an organisation carries) and `label` (the provider's name in the refusal). Fails closed: a timeout, a rate limit or a server error refuses the start. |
| `defaultName`, `nameMaxLength` | The app name when none is typed, and its longest length. |
| `conversion` | The code exchange: `method`, `url` and `headers` over `code`, the `expect`ed status and `codePattern`. |
| `credential` | `provider`, `name`, `fieldMap` (credential field to answer path), `defaults`, `required` and `writeTo` (where the source references the credential). |
| `facts`, `requiredFacts` | Public values kept on the source, such as the app id and slug. |
| `install` | `urlTemplate` over `facts`, the `callbackParam` the provider sends, its `pattern`, and the `credentialField` it is written to. |

The `github-app` template in `configurations/github-app` fills all of this in for GitHub, together with the signed JWT exchange above.

### ZGW JWT

Dutch government ZGW authentication using the VNG JWT standard. Uses `client_id` and `secret` from
`configuration.authentication`, and automatically includes `iss`, `iat`, and `user_id` claims.

### Basic Auth

Set credentials under `configuration.authentication`:

```json
{
  "configuration": {
    "authentication": {
      "username": "user",
      "password": "pass"
    }
  }
}
```

The `Authorization: Basic ...` header is generated automatically.

### PKIoverheid mTLS

For connections to Dutch government services requiring client certificate authentication. Configure the certificate path and key in the source's `configuration` field. Used by the StUF adapter and Digikoppeling-compliant integrations.

## Source Configuration Fields

| Field | Description |
|-------|-------------|
| `name` | Human-readable identifier |
| `slug` | URL-friendly unique identifier |
| `location` | Base URL of the external system |
| `type` | Protocol type (`json`, `xml`, `soap`, `ftp`) |
| `auth` | Authentication method identifier |
| `authorizationHeader` | Header name for the auth token (default: `Authorization`) |
| `headers` | Default headers added to every request |
| `query` | Default query parameters added to every request |
| `configuration` | Auth-specific configuration (OAuth params, cert paths). **`configuration.authentication` is where credentials belong.** |
| `authenticationConfig` | **Deprecated / vestigial — nothing reads it.** Retained only so existing data is not silently pruned; audit and remove it with `occ integriq:authentication-config` (ocon#232). |
| `timeout` | HTTP request timeout in seconds |
| `verify` | TLS certificate verification (boolean) |
| `isEnabled` | Whether the source is active |
| `logging` | Whether to log all calls to this source |

## Where Twig templates belong

Integriq renders Twig templates (`{{ source.… }}`, `{{ oauthToken(source) }}`, date expressions) only in what the source itself holds: its `configuration` and its `headers`. The request data a call carries is sent exactly as written and is never rendered. That covers the `query`, `headers`, `json`, `body`, `form_params` and `multipart` passed with the call, which includes:

- what a consumer sends to a proxy endpoint, and the parameters of a dashboard datasource
- a synchronization's `sourceConfig` and `targetConfig` headers, query and body (the synchronization itself still renders its `sourceConfig.endpoint`, and in incremental mode its `sourceConfig.query`, with `cursor` and `data` in context, but never with `source`)
- the headers, query and body of a flow's source call and of the source test dialog
- object payloads, form submissions and paging cursors

Earlier versions rendered those values too. That let a consumer, a form answer or an object field such as `{{ source.configuration.authentication.password }}` copy the source's credentials into an outgoing request. If a synchronization or flow still holds a template in one of those places, move it into the source's `configuration` (for example `configuration.headers.Authorization`). Until you move it, the call sends the literal text and Integriq logs a warning that names the source and the key ("per-call request data is not rendered as Twig"), without the value.

A proxy endpoint also never forwards the consumer's credential and session headers (`Authorization`, `Cookie`, the CSRF token, any header whose name contains auth, token, secret, password, api key or session) or the hop-by-hop and routing headers. The source's own headers and credentials win over what the consumer sends.

## Call Logging

When `logging` is enabled on a source, every HTTP request and response is stored in a `CallLog` entry. Logs include:

- Request method, URL, headers, and body
- Response status code, headers, and body
- Execution duration
- Associated synchronization or job reference

Logs are accessible via the Logs section in the Integriq UI and the `/api/logs` endpoint.

## Rate Limit Handling

Integriq detects rate limiting responses (HTTP 429, `Retry-After` headers, and common rate limit headers). When detected, the service throws a `TooManyRequestsHttpException` which causes the calling synchronization or job to back off and reschedule.

A page that answers 403 or 429 with `X-RateLimit-Remaining: 0` or a `Retry-After` counts as a spent quota. This is how GitHub says it. A flow step that runs the synchronization then waits until `X-RateLimit-Reset`, at least 60 seconds and at most one hour, and carries on. A 403 without those headers is a real refusal and fails the page.

## GitHub

Two GitHub sources come with integriq:

- **GitHub API** (`github-api`) calls `https://api.github.com`. It starts disabled. Create a credential named `github-publiccode` with provider `github` for your token, then enable the source. The token stays in the credential broker; the source only names it.
- **GitHub raw files** (`github-raw`) reads public files from `https://raw.githubusercontent.com`. It needs no account and does not count against your API limit.

GitHub code search allows 10 requests a minute and returns at most 1,000 results per query. To cover all of GitHub, split the search into shards, for example by file size (`size:0..500`, `size:501..1000`), and hang every shard's step directly off the trigger. Do not chain them: a chained step runs once per item of the step before it.

## YAML sources

Set `configuration.format` to `yaml` on a source whose pages are YAML. A page served with a YAML content type is read as YAML without it. A page that does not parse fails, so the run never mistakes it for an empty source.

## Implementation

- `lib/Service/CallService.php` — HTTP execution, template rendering, error handling
- `lib/Service/AuthenticationService.php` — OAuth token fetching, JWT generation, ZGW JWT
- `lib/Controller/SourcesController.php` — REST CRUD API
- `lib/Db/Source.php` — Entity
- `lib/Db/SourceMapper.php` — Database mapper
