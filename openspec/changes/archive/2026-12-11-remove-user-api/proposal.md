---
kind: code
depends_on: []
---

# Proposal: remove-user-api

## Why

Integriq carried its own user API: `POST /api/user/login`, `POST /api/user/logout`, `GET` and `PUT /api/user/me`, and two `OPTIONS` preflights with credentialed CORS through the `user_api_allowed_origins` setting. It was built for the tilburg-woo-ui front end and the old Softwarecatalogus setup. tilburg-woo-ui is archived and Portaliq replaces it. Nothing calls these routes any more: no fleet app, no Portaliq page and no integriq screen. A public login route with its own rate limiter, a second-factor check and a CORS allow-list is attack surface without a user.

## What changes

1. The six routes and `UserController` are removed.
2. The services that only served them are removed: `UserService`, `UserServiceInterface`, `UserApiOriginPolicy`, `SecondFactorGate`, `SecurityService`, `SecurityServiceInterface`, `LoginAttempt` and `LoginAttemptCounts`, with their container bindings.
3. Their unit tests, Playwright specs, Postman requests, the OpenAPI paths and the speed budget entry are removed.
4. The user API docs (`docs/user-api*.md`, `docs/security-best-practices.md`, `examples/other-app-integration.php`) are removed.
5. The `user-management-and-login` capability is removed. Its requirements are listed under REMOVED below.

## Rollback

Revert the merge. No data is stored by the removed code, so nothing needs migrating. A deployment that set `user_api_allowed_origins` keeps a dead app config key; `occ config:app:delete integriq user_api_allowed_origins` clears it.
