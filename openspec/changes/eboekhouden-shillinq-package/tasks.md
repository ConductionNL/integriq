# Tasks: eboekhouden-shillinq-package

- [ ] 0. integriq#5018 (read-only source guard) merged.
- [ ] 1. Verify shillinq's import-batch and staged-record schema slugs (D5) on its working branch.
- [ ] 2. Decide D3: a `session-login` authentication type, or a kind of the WP5 exchange shapes; build it through CallService, with tests (login, send, renew on 401, logout).
- [ ] 3. `configurations/eboekhouden-shillinq/sources/eboekhouden-api.json`: `readOnly: true`, `readOnlyAllow` session calls, `credentialRef` `eboekhouden-api-token`, `pace`, `retryPolicy`.
- [ ] 4. Mappings ported from #4915: ledger category `VW` → P, else B; relations from the detail endpoint; mutations in id order with the balance check and content hash; `sign-rule-unverified` on types 1–6.
- [ ] 5. Flows (D6) and a package test with synthetic fixtures; a test that the shipped source is read-only.
- [ ] 6. README: token only on the laptop, only with the guard on; the order (guard, package, Ruben's go).
- [ ] 7. Close #4915 as superseded (branch kept).
