# One webhook registration per repository

## Why

The `github-issues` package registered an organisation hook (`POST /orgs/{org}/hooks`). That needs the token's Organization permission "Webhooks" and an account that manages the organisation's hooks, which many installations do not grant: Conduction's token has repository permissions only (Issues, Metadata, Webhooks), and its sync scope is one repository. A repository hook per synced repository needs only the repository permission.

Two engine gaps stood in the way:

1. Registration had `perEvent` (one registration per listed event) but no way to make one registration per value of a configured list.
2. A removal rendered its delete request with only `id` and `event`, so a delete path that names a variable (`/orgs/{{ variables.organisation }}/hooks/{{ id }}`) rendered `/orgs//hooks/<id>` and the hook stayed at the provider.

## What changes

- `registration.perValue`: a context path to a list (for example `variables.repositories`). One registration per value, available as `{{ key }}` (also as `{{ event }}`) in create, read, refresh and delete. An empty list registers nothing, removes what was registered and answers `no-targets` (409 on the button).
- The delete request is rendered with the source's `variables` as well as `id` and `key`.
- `github-issues`: the `github-api` source registers one repository hook per entry of `configuration.webhook.variables.repositories` (`/repos/{{ key }}/hooks`). The organisation hook stays possible as an explicit overlay configuration, documented in the README. Source version 1.1.0.

## Impact

- An installation with an organisation hook registered by the previous package version keeps it until its source is re-imported; on the next ensure pass after the re-import the stored organisation id is deleted with the new (repository) delete path, which GitHub answers 404 and the state forgets. Remove the old organisation hook by hand, or keep the organisation configuration in the overlay.
