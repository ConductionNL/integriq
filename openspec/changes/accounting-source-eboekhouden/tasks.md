# Tasks: accounting-source-eboekhouden

## 1. Ground truth

- [x] 1.1 Read the vendor's OpenAPI document and list the endpoints, auth, paging, filters and rate limit. Verify: the table in `proposal.md` cites <https://api.e-boekhouden.nl/openapi/v1.json>.
  - Done 19 Dec 2026 from `e-Boekhouden API v1` (OpenAPI 3.1.1).
- [ ] 1.2 Record real answers from a test administration (one of each mutation type, a 401, a 429) and pin the sign rules of D6. Verify: fixtures under `tests/fixtures/eboekhouden/recorded/` with no token and no real relation data.
  - Needs an e-Boekhouden test administration and API token; Ruben's.

## 2. Contract and adapter

- [x] 2.1 `AccountingSourceInterface`, `Cursor`, `UnsupportedBySource` under `lib/Service/Adapter/Saas/Accounting/`. Verify: PHPUnit on a fake source.
  - 19 Dec 2026: plus `MutationPage` and `AccountingSourceException`; exercised through `EBoekhoudenSourceTest`.
- [x] 2.2 `EBoekhoudenClient` with the method allowlist, session login/renew/revoke and `Retry-After` handling. Verify: PHPUnit for REQ-ACS-002 and both REQ-ACS-003 rate-limit cases with a mocked HTTP client.
  - 19 Dec 2026: `EBoekhoudenClient`, the `EBoekhoudenTransport` seam and `NextcloudEBoekhoudenTransport`; `tests/Unit/Service/Adapter/Saas/Accounting/EBoekhoudenClientTest.php` (allowlist, refused write sends nothing, token only in the session body, one 429 waits, a second ends the pull, 401 renews once, refused login fails closed).
- [ ] 2.3 `EBoekhoudenSource`: mapping of ledgers, relations, mutations (D6) and balances, `sourceRef` and content hash. Verify: PHPUnit for REQ-ACS-001 and the re-run scenario of REQ-ACS-003 against `tests/fixtures/eboekhouden/documented/`.
  - 19 Dec 2026: built and tested against the documented fixtures (`EBoekhoudenSourceTest`: ledgers, relations, balanced mutations in id order, cursor as `id[gt]`, re-run gives identical refs and hashes, balances). Stays open until 1.2: the type 1–6 sides and the VAT split onto a VAT ledger are provisional and raise `sign-rule-unverified`.
- [x] 2.5 `AccountingSourcePullRequestedEvent`, `AccountingSourcePullService` and its listener: the typed command shillinq reads the source through (REQ-ACS-006). Verify: PHPUnit for both REQ-ACS-006 scenarios with a fake source.
  - 19 Dec 2026: the event (CommandAnswer result slot, never a credential), `AccountingSourcePullService` (resolves the app's declared connection through `ConnectionCallService::linkedSource`, refuses a source that is not `eboekhouden-session` or is disabled, opens it through `EBoekhoudenSourceFactory`, answers ledgers, relations, one mutation page, next cursor, findings and the period's balances) and `AccountingSourcePullRequestedListener` (never throws; a failure is `pull-failed`, logged without its message). Bound in `EventListenerBindings`, registration-order fixture updated. `AccountingSourcePullServiceTest`. shillinq's reader is `accounting-source-import` task 1.2.
- [x] 2.6 Keep the cursor and the latest pulls on the connection (design: "the cursor is the highest id seen, stored per administration on the connection"). Verify: PHPUnit.
  - 19 Dec 2026: `AccountingSourcePullLog` writes `configuration.pullState` (`cursor`, `lastPullAt`, the last ten pulls with app, outcome, refusal code, mutation and finding counts) on the source after every pull through `AccountingSourcePullService`; the cursor only moves up, a balances-only read (cursor past every id) and a refusal move nothing, and a failed write never fails the pull. No token is written. `AccountingSourcePullLogTest`. The connection screen (3.3) reads it.
- [x] 2.4 Credential handling and `withholdBodies` on the `eboekhouden` connection. Verify: PHPUnit for REQ-ACS-004.
  - 19 Dec 2026: `EBoekhoudenSourceFactory` reads the API token through the broker's `resolveInjectable` (inject-only; a host-locked or empty credential fails closed as `login-failed`), `EBoekhoudenSourceFactoryTest`. The adapter calls the vendor through its own transport, not the generic call engine, so it writes no call-log body at all; `withholdBodies` is set on the template (3.1) for any generic call made on the source.

## 3. Template and screen

- [x] 3.1 Seed the `eboekhouden` source template (base URL, no organisation values, disabled). Verify: seed PHPUnit and the catalogue golden hashes.
  - 19 Dec 2026: `lib/Settings/register.d/eboekhouden-source-template.json` (slug `eboekhouden`, `auth: eboekhouden-session`, `withholdBodies`, empty `credentialId`, disabled), `tests/Unit/Settings/EBoekhoudenSourceTemplateFragmentTest.php`, both `CatalogRegistrySeedGoldenTest` hashes (the template adds one catalogue entry; checked that without it the old hashes still pass). The transport seam is bound in `ServiceBindings` (registration-order fixture and `ServiceRegistrarTest` updated).
- [x] 3.2 Draw the connection settings board on identity.conduction.nl/screens (API token, administration, cursor, last pull, re-pull a period). Verify: board link in this task.
  - 19 Dec 2026: `integriq/IqAccountingSource`, https://identity.conduction.nl/screens/board.html?id=integriq/IqAccountingSource (design-system#1575).
- [x] 3.3 Build the screen from the board. Verify: Playwright against a mock-mode source.
  - 19 Dec 2026: on SourceDetail in `src/manifest.json`, both widgets gated with `visibleWhen` on `auth == eboekhouden-session` (REQ-ACS-007): `src-accounting-pull` (data: `configuration.pullState.cursor` and `lastPullAt`; the token never) and `src-accounting-pulls` (record-list table over `configuration.pullState.history` through `objectRows`, footer link to shillinq's accounting-source reconciliation for a re-pull, ADR-041). The data widget shows only dotted fields the schema declares, so `register.d/sources-zz-accounting-source-pull-state.json` declares `configuration.pullState` (source schema 1.10.0). en/nl strings, schema-l10n ratchet at baseline. `tests/vitest/accountingSourceManifest.spec.js`; `tests/e2e/accounting-source-pull-state.spec.ts` seeds a disabled source with a pull state (mock mode, no vendor call) and passes both scenarios on a sandbox stack (NC 35, sqlite). The credential reference is not on the card yet: the adapter reads `configuration.authentication.credentialId` while the schema documents `configuration.authentication.credentialRef.credentialId`; settle that first.
  - 19 Dec 2026, settled: the adapter keeps `configuration.authentication.credentialId`. That is the convention of integriq's other custom-session source, `passwork-session` (`PassworkSourceCall`, `passwork-source-template.json`, on main). `credentialRef.credentialId` is the generic call engine's pointer, which it resolves and injects itself; this source is never called by the generic engine, so a `credentialRef` there would be a reference nothing resolves. The card keeps the credential off: it is a broker id, not useful to read, and the token status belongs to the broker's own credential screen.

## 4. Close out

- [x] 4.1 Strings in every shipped locale. Verify: the l10n checks.
  - 19 Dec 2026: the change's user-visible strings are the source page's (task 3.3) and the `pullState` schema titles and descriptions; the adapter shows none (no `t()` in `lib/Service/Adapter/Saas/Accounting`). All are in `en.json` and `nl.json` and rebuilt with `l10n:build`; the other locales leave them absent and fall back to English, as the repo's l10n rules allow (`en` required, others optional). `test:l10n`, `check:l10n-js`, `check:backend-l10n` and `check-schema-l10n` (0 uncovered, baseline 0) pass.
- [ ] 4.2 Archive. Verify: `openspec validate accounting-source-eboekhouden --strict`.
