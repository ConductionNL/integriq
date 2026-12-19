# Design: accounting-source-eboekhouden

## Context

shillinq imports a book once, from an XAF 3.2 auditfile plus companion CSVs (`ImportPipelineService`, `AuditfileParser`, `EBoekhoudenProfile`; spec `administration-import-migration`). For a parallel run the book has to follow the old package for weeks. integriq owns outbound SaaS bridges (`saas-productivity-connectors`, ADR-022); shillinq consumes them by slug.

## Decisions

### D1 — One contract, the parser's shape

`AccountingSourceInterface` returns the structure `AuditfileParser::parse()` returns:

```
ledgerAccounts  [{code, name, rgsCode, type}]
relations       [{code, name, kvk, vat, email, phone, type}]
journals        [{journalId, transactions: [{transactionId, date, description, lines: [{accountCode, amount, amountType}]}]}]
findings        [{severity, code, message, context}]
```

plus one field the file route lacks: every record carries `sourceRef`, `"<source>:<administration>:<kind>:<remote id>"`. shillinq keys its upsert on `sourceRef`, so a re-run writes nothing new (idempotency is a property of the key, not of the cursor).

Methods: `ledgerAccounts()`, `relations()`, `mutationsAfter(Cursor)` (returns a page plus the next cursor), `balances(from, to)`, `openItems()`. A package that cannot do one of them throws `UnsupportedBySource`; the contract never fakes data.

### D2 — Incremental by mutation id, verified by date

e-Boekhouden's mutation ids are numeric and `GET /v1/mutation` filters `id[gt]=<n>`. The cursor is the highest id seen, stored per administration on the connection. Paging is `limit=2000` with `offset` until a page returns fewer than `limit` items.

An id cursor misses an edit to an older mutation. Two things close that gap: the reconciliation report (D5) flags any period whose totals differ, and a period re-pull (`date[range]=<first>,<last>`) re-reads that period; records whose content hash changed are updated in place, records gone from the source are reported, never deleted silently.

### D3 — Read-only by construction

The e-Boekhouden HTTP client has a method allowlist: `GET` on any path, `POST` and `DELETE` on `/v1/session` only. Anything else throws before a request leaves integriq. The adapter has no write method at all. A unit test proves the allowlist refuses `POST /v1/mutation`.

### D4 — Session and limits

`POST /v1/session` with `{accessToken, source: "integriq"}`; the session token is kept in memory for one pull, renewed when `expiresIn` has passed or on a `401`, and revoked with `DELETE /v1/session` at the end of the pull. The API token comes from the broker as an inject-only credential and is never logged; call-log bodies for this connection are withheld (`withholdBodies`), because mutations carry amounts and relation data.

On `429` the client waits `Retry-After` seconds (capped at 120) and repeats once; a second `429` ends the pull with a finding and keeps the cursor where it was.

### D5 — Reconciliation is a trial balance per period

For each period in scope: e-Boekhouden `GET /v1/ledger/balances?from=<start>&to=<end>` against shillinq's ledger totals for the same codes and dates. The report lists per code: source balance, shillinq balance, difference; a period is green only when every difference is 0.00. It also lists codes that exist on one side only. This is the parallel-run acceptance check.

### D6 — Mapping mutations to journal lines

- Type 7 (general journal entry): each row is a line on `row.ledgerId`.
- Types 1–6: the mutation's `ledgerId` is the counter-ledger (bank, debtors, creditors); the rows are the other side, the VAT goes to the VAT ledger of `row.vatCode`.
- `inExVat` decides whether `row.amount` includes VAT.

The sign rules for types 1–6 are not stated in the vendor document. They are recorded from a test administration (task 1.2) and pinned in fixtures; until then the mapper emits a `warning` finding `sign-rule-unverified` on every type 1–6 mutation, and the reconciliation report is the gate.

## Open questions

- Retention of mutation ids after a delete in e-Boekhouden (does an id get reused?). Checked against a test administration in task 1.2.
- Whether `GET /v1/ledger/balances` without `costCenterId` includes all cost centres (assumed yes; checked in 1.2).
