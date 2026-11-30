# Tasks: sources-per-user-oauth

Kind: code. Size M. Row `buildiq:int-per-user-oauth`.

## Implementation tasks

### Task 1: Per-user references and resolution
- **spec_ref**: `openspec/changes/sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-source-can-call-with-the-signed-in-users-own-account-req-puoa-001`
- **files**: `lib/Service/BrokeredCallService.php`, `lib/Settings/integriq_register.json` (source credentialRef shape)
- **acceptance_criteria**:
  - GIVEN two users with their own token sets WHEN each calls the same endpoint THEN each call is made with that user's credential
  - GIVEN a sessionless job on a per-user source WHEN it runs THEN it is refused with a message naming the reason
- [x] Implement
- [x] Test (PHPUnit with a fake broker; no fallback to a shared credential)

### Task 2: The connect prompt
- **spec_ref**: `openspec/changes/sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-user-without-a-connected-account-is-sent-to-connect-it-req-puoa-002`
- **files**: `lib/Service/EndpointService.php`, `lib/Http/ProblemResponse.php`
- **acceptance_criteria**:
  - GIVEN a user without a token set WHEN they call a per-user endpoint THEN the answer is 401 with type connect-account-required and a connectUrl at the broker
- [x] Implement
- [x] Test (PHPUnit; Newman)
  - [x] PHPUnit: `ConnectAccountPromptTest`, `EndpointServiceMessageValidationTest::testAPerUserSourceWithoutAnAccountAnswersTheConnectPrompt` (red with the catch removed), `CallServiceTest::testAMissingPerUserAccountIsNotLoggedAsAConfigError`.
  - [x] Newman: `tests/postman/integriq-per-user-oauth.postman_collection.json` (10 requests, 18 assertions). A per-user source at `microsoft` behind an `api` endpoint. A colleague who never connected, and the administrator who has no account either, each get 401 `connect-account-required` naming the provider, with `connectUrl` at OpenRegister's `POST /api/credentials/oauth2/start?provider=microsoft&scope=personal`, and no shared credential is used. A call without a signed-in user is refused with 409 (no detail on the public answer), and the call log entry says it ran "without a signed-in user" (REQ-PUOA-001). Live 29 Nov 2026 (sandbox: Nextcloud 34.0.6, MariaDB, OpenRegister main 232b9774, integriq development): 18/18, twice, nothing left behind. Not covered here: connecting an account and the call succeeding afterwards. That needs a configured OAuth provider (the broker's start answers 400 "Invalid connection request" for an unconfigured one) and stays with task 3's Playwright run.

### Task 3: Source page option and the personal overview
- **spec_ref**: `openspec/changes/sources-per-user-oauth/specs/http-call-engine/spec.md#requirement-a-user-sees-and-disconnects-their-own-accounts-req-puoa-003`
- **files**: the source detail page, `lib/Settings/PersonalSection.php`, `lib/Settings/PersonalConnectedAccounts.php`, `src/views/PersonalConnectedAccounts.vue`, `appinfo/info.xml`, `l10n/nl.json`, `l10n/en.json`
- **acceptance_criteria**:
  - GIVEN a user with one connected account WHEN they disconnect it in personal settings THEN their next call gets the connect prompt again
- [x] Implement
  - As built: the overview is a "Connected accounts" section in the app's settings dialog (`src/components/settings/ConnectedAccountsSection.vue`, in CnAppRoot's `#user-settings-sections`), not a Nextcloud personal settings page: the fleet's build rules keep user settings in the app's settings modal. It lists the caller's personal, not disabled `oauth2-token-set` credentials from OpenRegister's `GET /api/credentials` (provider, the account identity the provider returned, connected on) and disconnects through the broker's `DELETE /api/credentials/oauth2/{id}`. The broker keeps no last-use date, so none is shown. The source form offers "Each user's own account" under the brokered switch, with the catalogue's OAuth 2.0 providers, and writes `credentialRef: {provider, perUser: true}`.
- [x] Test (Playwright end to end against the broker's connect flow with a mock provider)
  - [x] Vitest: `tests/vitest/connectedAccounts.spec.js` (listing filter, identity, disconnect URL, the section's list, disconnect and errors, the per-user reference and provider options).
  - [x] Playwright: `tests/e2e/personal-connected-accounts-connect-flow.spec.ts` walks the broker's real connect flow against a Mastodon stand-in (`tests/e2e/support/mock-mastodon-oauth.py`; Mastodon is the catalogue's per-instance provider, which registers its client at the instance, so the server needs no client id). It is skipped unless `INTEGRIQ_E2E_MOCK_OAUTH_ORIGIN` names a staged mock (see its header). The user gets the connect prompt, starts at the broker, signs in at the provider, and their next call goes out with their own token and answers. They disconnect in the settings dialog, and the call after that gets the prompt again.
    - 2026-11-29 live (sandbox Nextcloud 34.0.6 + MariaDB, OpenRegister main abdb1d7d, integriq development 37e5f145): 1 passed, twice. The first runs found an app red: the prompt's `connectUrl` did not name integriq in `allowedApps`, and the broker refuses every brokered call on a credential whose allowedApps does not list the caller, so an account connected from the prompt could never answer the call that asked for it (403 "Request not permitted"). `ConnectAccountPrompt::connectUrl()` now passes `allowedApps[]=openconnector` (`BrokeredCallServiceInterface::APP_ID`).
    - `personal-connected-accounts.spec.ts` (the broker answered in the browser) was red too, as spec drift: the page reaches the broker under `/api/v1/credentials` and the route only matched `/api/credentials`. Both prefixes now match. The listing route also no longer catches the settings dialog's own Credentials section (`?scope=personal`). 1 passed, three times.

## Build notes

Task 1 is built: `credentialRef` accepts `{"provider": "<slug>", "perUser": true}`, and `BrokeredCallService::prepare()` resolves it to the signed-in user's own enabled personal credential at that provider, with no fallback. A sessionless call is refused, no account raises `PerUserAccountNotConnectedException` (carrying the provider for task 2), and two accounts are refused rather than guessed. The source schema moves to 1.5.0. Task 2 is built (pass 2): `CallService` lets `PerUserAccountNotConnectedException` through instead of logging it as a 409 configuration error, and `EndpointService` answers it with `ConnectAccountPrompt`: 401, type `connect-account-required`, the provider, and `connectUrl` at OpenRegister's `credentialOauth2#start` for a personal account, with the caller's Referer as `returnUrl`. Task 3 is built (pass 3) as a section of the app's settings dialog instead of a personal settings page, with the per-user option on the source form.

## Verification
- [x] `openspec validate sources-per-user-oauth --type change --strict` passes (openspec 2.2.0, 25 Nov 2026)
- [x] No token value appears in any integriq object, log or response, asserted in a test
  - `BrokeredCallServiceTest::testNoTokenValueReachesAnObjectALogOrTheAnswer`: a per-user call is prepared and dispatched against a broker that holds the token; the prepared call, the broker request, every log line and the answer carry the credential id at most, and integriq never asks the broker for the raw token.
- [x] PHPUnit, Newman and Playwright run, exit codes read
  - 30 Nov 2026, live (live-integriq-1): NC 34.0.6 on MariaDB, php -S, OpenRegister main, integriq development. PHPUnit `ConnectAccountPromptTest`, `BrokeredCallServiceTest`, `EndpointServiceMessageValidationTest::testAPerUserSourceWithoutAnAccountAnswersTheConnectPrompt`, `CallServiceTest::testAMissingPerUserAccountIsNotLoggedAsAConfigError`: 54 tests, exit 0. Newman `tests/postman/integriq-per-user-oauth.postman_collection.json`: 10 requests, 20 assertions, 0 failed, exit 0. Vitest `connectedAccounts.spec.js`: 7 passed. Playwright `personal-connected-accounts.spec.ts` + `personal-connected-accounts-connect-flow.spec.ts`, the latter staged as its header says (hosts entry, sandbox CA imported with `occ security:certificates:import`, `allow_local_remote_servers`, the name in NO_PROXY, `mock-mastodon-oauth.py` on 443): 2 passed, exit 0; the mock served authorize, token, verify_credentials and revoke.
