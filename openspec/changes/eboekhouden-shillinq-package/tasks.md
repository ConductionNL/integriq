# Tasks: eboekhouden-shillinq-package

- [ ] 0. integriq#5018 (read-only source guard) merged.
- [x] 1. shillinq side checked (22 Dec): #4059 is built and pulls through `AccountingSourcePullRequestedEvent`; D5 keeps that contract.
- [ ] 1b. Generic listener for the pull event: connection slug → package pull flow → its output (no provider names).
  From #4915 (branch `feature/hub-eboekhouden-connector-1219`) the generic-named part can be ported: `Event/AccountingSourcePullRequestedEvent`, `EventListener/AccountingSourcePullRequestedListener`, `Adapter/Saas/Accounting/{AccountingSourcePullService, AccountingSourcePullLog, Cursor, MutationPage, UnsupportedBySource, AccountingSourceException}` and `register.d/sources-zz-accounting-source-pull-state.json`, with `AccountingSourcePullService` changed to run the package flow instead of an `AccountingSourceInterface` implementation. Dropped: the `EBoekhouden/*` classes, `EBoekhoudenSourceFactory` and `register.d/eboekhouden-source-template.json` (their facts move into the package).
- [ ] 2. Decide D3: a `session-login` authentication type, or a kind of the WP5 exchange shapes; build it through CallService, with tests (login, send, renew on 401, logout).
- [ ] 3. `configurations/eboekhouden-shillinq/sources/eboekhouden-api.json`: `readOnly: true`, `readOnlyAllow` session calls, `credentialRef` `eboekhouden-api-token`, `pace`, `retryPolicy`.
- [ ] 4. Mappings ported from #4915: ledger category `VW` → P, else B; relations from the detail endpoint; mutations in id order with the balance check and content hash; `sign-rule-unverified` on types 1–6.
- [ ] 5. Flows (D6) and a package test with synthetic fixtures; a test that the shipped source is read-only.
- [ ] 6. README: token only on the laptop, only with the guard on; the order (guard, package, Ruben's go).
- [ ] 7. Close #4915 as superseded (branch kept).
