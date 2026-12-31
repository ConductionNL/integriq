---
kind: code
depends_on: []
---

# Proposal: github-app-connection

## Summary

A GitHub App connection is one documented integriq feature that any GitHub consumer reuses: an App id, an installation id, a private key and a webhook secret, held together as one inject-only credential in OpenRegister's credential broker. integriq mints and caches installation tokens from it, tests it, shows what it may do, and warns when a consumer needs more. The issue-tracker sync is the first consumer; the publiccode harvest and future GitHub sources can follow.

## Why

- The GitHub ↔ dossiq sync (change `issue-tracker-sync`) needs a GitHub App. Its token code lived inside the sync, and the setup steps lived only in an internal note. A second GitHub consumer would have copied both.
- An administrator setting up an App needs to know which permissions each consumer needs, and needs a test that says which value is wrong before the first sync run fails.

## What integriq already has

- The App JWT (RS256), the installation token exchange, the in-memory cache with renewal two minutes before expiry and the personal-token refusal (`issue-tracker-sync` task 2.2, REQ-ITS-002).
- The broker read of the App credential as a JSON object (`issue-tracker-sync` task 3.2).
- GitHub webhook signature checks, scheme `github` (REQ-WHS-003).

## What changes

- The token provider and the credential reader move from `IssueTrackerSync` to a shared `OCA\Integriq\Service\GitHubApp` namespace, unchanged in behaviour. The credential may also carry the App's webhook secret.
- A connection test (`GitHubAppConnectionCheck`, admin endpoint `POST /api/github-app/connections/test`): `GET /app`, `GET /app/installations/{id}`, `GET /installation/repositories`.
- A permission check per consumer (`GitHubAppPermissions`) that warns about missing permissions and webhook events.
- An admin docs page "Connect GitHub with a GitHub App".
- A board for the connection on the Connections tab, then the screen after it.

## Out of scope

- Moving webhook signature verification onto the connection's secret (the `github-issues-webhook` consumer keeps its own secret for now).
- GitHub Enterprise Server hosts other than through the existing `apiBase` parameter.
