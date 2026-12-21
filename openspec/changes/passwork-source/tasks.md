# Tasks: passwork-source

## 1. Ground truth

- [x] 1.1 Check that OpenRegister's credential broker can overwrite a non-OAuth2 credential in place, the way `OAuth2ConnectionWriter` does. If it cannot, open the OpenRegister change for it first and link it here. Verify: a PHPUnit against the broker that writes a pair and reads it back under the same id.
  - Checked 13 Dec 2026: it cannot. `CredentialBrokerInterface` has no write to an existing credential; `OAuth2RefreshService::persist()` covers token sets only, and `PUT /api/credentials/{id}` needs the owner's session. OpenRegister change `broker-rewrites-an-injectable-secret-in-place` opened in ConductionNL/openregister#15609 (in-process `rewriteInjectable()` behind the resolve guards and the per-credential lock). Its task 1.2 PHPUnit is this task's check; tick this task when it merges. Tasks 3.1 waits on it; 1.2, 2.1 and 2.2 do not.
  - openregister#15609 merged (14 Dec 2026), so this is ticked.
- [ ] 1.2 Record a Passwork token-expired answer and a refresh answer from a test account. Verify: fixtures under `tests/fixtures/passwork/` with no real token.
  - Blocked (external, 15 Dec 2026): needs a Passwork test account to record real answers; no agent holds one. Row in BLOCKED-EXTERNAL.md.

## 2. Declarations and calls

- [x] 2.1 `withholdBodies` and `passHeaders` in `connections.schema.json`, `ConnectionDeclarationValidator` and the connection row. Verify: validator PHPUnit, including the refused `Authorization`.
  - The connection row needs no change: the sync stores the whole entry as `declaration` (`ConnectionRegistryService`), so both fields reach the row as declared. Header names are RFC 9110 tokens; `Authorization`, `Proxy-Authorization`, `Cookie` and `Host` are refused in any letter case.
- [x] 2.1b The matching hydra D2 contract PR (split out of 2.1: the hydra connection-registry design names the declaration fields). ConductionNL/hydra#837.
- [x] 2.1c After this change's PR merges: copy `lib/Settings/connections.schema.json` into ConductionNL/.github `hydra-gates/scripts/schemas/connections.schema.json` with the merge commit in its `$comment` and in `SOURCE_COMMIT` of `check_connections_declaration.js`; until then the connections-declaration gate refuses a file that uses `withholdBodies` or `passHeaders`.
  - Open as ConductionNL/.github#1058 (15 Dec 2026: its vendored schema equals main's `lib/Settings/connections.schema.json` apart from `$comment`, checks green, waiting on the merge).
  - ConductionNL/.github#1058 merged (merge commit e57bb86d); checked 19 Dec 2026 that the vendored schema equals main's `lib/Settings/connections.schema.json` apart from `$comment`, so this is ticked.
- [x] 2.2 `headers` on `ConnectionCallRequestedEvent`, filtering in the listener, and a forced `withholdBodies` in both the listener and the health probe. Verify: listener PHPUnit for both REQ-CONN-010 scenarios.
  - Filtering and the forced option sit in `ConnectionCallService::call()` (the listener's service), with `PassHeaderRules::passed()`; `tests/Unit/Service/ConnectionCallDeclarationTest.php`. The health probe needed no change: it runs through `SourceTestService` with `persistLog: false`, so it writes no call log for any connection.

## 3. Passwork session

- [x] 3.1 `passwork-session` in `AuthenticationService` with refresh once, in-place write-back, a per-credential lock and re-read. Verify: PHPUnit for the three REQ-PWK-001 scenarios.
  - The session itself is `lib/Service/Passwork/PassworkSession` with `BrokerPassworkCredentialStore` (integriq#4825), not `AuthenticationService`: the type needs the response, which the Twig auth functions never see. `tests/Unit/Service/Passwork/PassworkSessionTest.php` covers the three scenarios.
  - The call path: a source with `auth: "passwork-session"` names its inject-only credential in `configuration.authentication.credentialId` (a reference, not a secret). `CallService::dispatchRequest()` sends it through `PassworkSourceCall`, which drops any caller `Authorization`, sets the bearer, takes the refresh's `X-Master-Key-Hash` from the headers the connection passed, and answers a session failure as a 502 with `error`. An asynchronous dispatch is settled synchronously. `tests/Unit/Service/CallServicePassworkTest.php`.
- [x] 3.2 Seed the `passwork` template and offer it in Add integration for key `passwork`. Verify: the seed PHPUnit, then Playwright on the Integrations page against a mock-mode Passwork source. Drop the `@e2e exclude` line it covers.
  - Seed half done (14 Dec 2026): `lib/Settings/register.d/passwork-source-template.json` (slug `passwork`, `auth: passwork-session`, `X-Response-Format: raw`, empty `location` and `credentialId`, disabled), `tests/Unit/Settings/PassworkSourceTemplateFragmentTest.php`, and the two golden hashes of `CatalogRegistrySeedGoldenTest` (the template adds one catalogue entry). Add integration offers it through the connection's `sourceTemplate: passwork` (`ConnectionProbeService::linkTemplate`). Still open: the Playwright run against a mock-mode Passwork source, and with it the `@e2e exclude` line.
  - Playwright half done (14 Dec 2026): `tests/e2e/passwork-source.spec.ts` links Keepiq's connection from the template in Add integration, sets the base URL and the credential, probes, and checks that a mock Passwork (node http in the test process, 127.0.0.1 is on `egress_allowed_hosts` in CI) saw `GET /api/v1/vaults` with the access token and `X-Response-Format: raw`, that the row reads configured and that no body is kept. The run found that the connection probe always called the source root, which Passwork answers with 404: a source now names its probe path in `configuration.probeEndpoint` (a path on `location`; anything else falls back to the root), the template sets `/api/v1/vaults`, `ConnectionProbeServiceTest::testProbeCallsTheSourcesProbeEndpoint`. The `@e2e exclude` line is dropped.

## 4. Close out

- [x] 4.1 Strings in every shipped locale. Verify: the l10n check.
  - Checked 15 Dec 2026: the change adds no user-visible string. No `t()`/`n()` call in `src/` and no `$l->t()` in `lib/` names Passwork; the seeded `passwork` source's name and description are object data, not schema strings. `npm run test:l10n`, `check:schema-l10n` (0 uncovered), `check:backend-l10n` and `check:l10n-js` are green on main.
- [ ] 4.2 Archive the change. Verify: `openspec validate passwork-source --strict`.
  - Waits on 1.2 (external; 2.1c is done); never archived with open tasks.
