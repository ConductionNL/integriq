# Tasks: passwork-source

## 1. Ground truth

- [ ] 1.1 Check that OpenRegister's credential broker can overwrite a non-OAuth2 credential in place, the way `OAuth2ConnectionWriter` does. If it cannot, open the OpenRegister change for it first and link it here. Verify: a PHPUnit against the broker that writes a pair and reads it back under the same id.
- [ ] 1.2 Record a Passwork token-expired answer and a refresh answer from a test account. Verify: fixtures under `tests/fixtures/passwork/` with no real token.

## 2. Declarations and calls

- [ ] 2.1 `withholdBodies` and `passHeaders` in `connections.schema.json`, `ConnectionDeclarationValidator` and the connection row. Add the matching hydra D2 contract PR. Verify: validator PHPUnit, including the refused `Authorization`.
- [ ] 2.2 `headers` on `ConnectionCallRequestedEvent`, filtering in the listener, and a forced `withholdBodies` in both the listener and the health probe. Verify: listener PHPUnit for both REQ-CONN-010 scenarios.

## 3. Passwork session

- [ ] 3.1 `passwork-session` in `AuthenticationService` with refresh once, in-place write-back, a per-credential lock and re-read. Verify: PHPUnit for the three REQ-PWK-001 scenarios.
- [ ] 3.2 Seed the `passwork` template and offer it in Add integration for key `passwork`. Verify: the seed PHPUnit, then Playwright on the Integrations page against a mock-mode Passwork source. Drop the `@e2e exclude` line it covers.

## 4. Close out

- [ ] 4.1 Strings in every shipped locale. Verify: the l10n check.
- [ ] 4.2 Archive the change. Verify: `openspec validate passwork-source --strict`.
