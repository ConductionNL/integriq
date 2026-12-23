# eboekhouden-shillinq-package

## Why

integriq#4915 built a live, read-only e-Boekhouden connector for the parallel run of
Conduction's books in shillinq, the old way: provider classes in integriq
(`EBoekhoudenClient`, `EBoekhoudenSource`, `EBoekhoudenTransport`), a provider-shaped
`AccountingSourceInterface` and an event for shillinq. Ruben's rule since 21 Dec
(integrations-as-flow-configuration): syncs are OpenRegister flows configured in integriq,
and no provider code lives in integriq or OpenRegister. This change replaces
`accounting-source-eboekhouden` with the same capability as a configuration package.

## What changes

- A configuration package `configurations/eboekhouden-shillinq/`: one generic source
  `eboekhouden-api` (read-only, see below), mappings, and flows on the generic nodes
  (source-call, source-paginate, apply-mapping).
- Flows: ledgers, relations, mutations (cursor `id[gt]`) and period balances, returned to
  shillinq's built import pipeline (#4059) through its existing typed pull command, answered
  by a generic integriq listener that runs the package's flow. A backfill and a nightly
  incremental run. Read-only, always.
- The source sets `readOnly: true` with `readOnlyAllow` = `POST /v1/session`,
  `DELETE /v1/session` (integriq#5018, source-read-only-guard). Its `credentialRef` is the
  organisation credential `eboekhouden-api-token` (provider `generic-apikey`, allowedApps
  integriq), which lives only on Ruben's laptop.
- Generic capabilities only where missing, named by what they do: a session login made
  through the call engine (so the read-only guard judges it). 429 + Retry-After is covered
  by the source's `pace` setting, which treats Retry-After as a spent budget.
- #4915's mapping knowledge (ledger categories, balanced mutations, content hash) moves
  into the package's mappings, its fixtures into package tests (synthetic values only).
  #4915 is closed as superseded once the package PR is open; its branch is kept.

## Order

1. integriq#5018 (the guard) merges first, after the coordinator read its code.
2. This package PR, held by `iafc-merge-train` until the Jira/GitHub programme PRs are in.
3. The first live read on the laptop only, after Ruben's go.

## Impact

No route or migration change in this design step. The provider classes of #4915 never
land on main.
