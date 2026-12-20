# Design: github-app-connection

## D1. The connection is a broker credential

A GitHub App connection is one inject-only credential in OpenRegister's credential broker whose value is a JSON object:

```json
{"appId": 123456, "installationId": 456789, "privateKeyPem": "-----BEGIN RSA PRIVATE KEY-----...", "webhookSecret": "..."}
```

`webhookSecret` is optional. The credential id is the connection id: a consumer stores only that id (for the issue-tracker sync, `credentialId` in `issue_tracker_sync`) and never a token of its own. A host-locked proxy credential is refused, because integriq must sign the App JWT itself. No new OpenRegister schema is added: the broker already keeps the secret encrypted, inject-only and out of every API answer, and a second store would duplicate it (ADR-022).

## D2. Tokens

`GitHubAppTokenProvider` (moved, unchanged): an App JWT with `iat` 60 s in the past and `exp` 9 minutes ahead, signed RS256 with the key; `POST /app/installations/{id}/access_tokens`; the installation token kept in the provider's memory and renewed 2 minutes before `expires_at`. It is never stored or logged. A personal access token (`ghp_`, `github_pat_`, `gho_`, `ghu_`) given as the key is refused without echoing it.

## D3. The connection test

Three read-only calls, in order, stopping at the first failure:

1. `GET /app` with the JWT: proves the key and the App id belong together; gives the App's slug and name.
2. `GET /app/installations/{installationId}` with the JWT: proves the installation is the App's; gives the permissions actually granted (an owner may not yet have accepted new permissions, so this is the source, not `GET /app`) and the webhook events.
3. `GET /installation/repositories` with an installation token: proves the token exchange; gives the repositories the installation may see (first 100 listed, the total counted).

The answer is `{ok: true, app, account, permissions, events, repositories, repositoryCount, webhookSecret: bool, warnings}` or `{ok: false, step, message}` with `step` one of `credential`, `app`, `installation`, `token`, `repositories`. It never carries the key, a token or the webhook secret.

## D4. Permissions per consumer

`GitHubAppPermissions::CONSUMERS` lists what each consumer needs. GitHub levels rank `read` < `write` < `admin`. `warnings` names, per consumer, each permission missing or too low, and each webhook event the installation does not receive.

| Consumer | Permissions | Webhook events |
| --- | --- | --- |
| `issue-tracker-sync` | Issues: write, Metadata: read | `issues`, `issue_comment`, `label` |

## D5. Screen

The connection is set up on the Connections tab of integriq's admin settings (`/settings/admin/integriq#connections`), beside the issue sync section (ADR-079). The board (`IqGitHubAppConnection`) is drawn first on identity.conduction.nl/screens: credential id, a Test button, the App and account, granted permissions, events and repositories, and the warnings per consumer.
