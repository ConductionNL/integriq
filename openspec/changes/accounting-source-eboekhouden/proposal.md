---
kind: code
depends_on: []
---

# Proposal: accounting-source-eboekhouden

## Summary

Conduction moves its books from e-Boekhouden.nl to shillinq. For a parallel-run period both books stay live: the old package keeps taking entries while shillinq is checked against it. A one-off file import (shillinq's XAF route, `EBoekhoudenProfile`) cannot follow a moving book, so integriq gets a **read-only accounting source**: a generic adapter that pulls ledger accounts, relations and mutations from an accounting package, incrementally, and hands them to shillinq in the same normalised shape the XAF parser produces.

e-Boekhouden.nl is the first package behind it. Exact Online, Moneybird and SnelStart follow the same contract later.

## Why

- Ruben van der Linde, 19 Dec 2026: the books move to shillinq with a live connector for a parallel-run period, not a one-off file import.
- `saas-productivity-connectors` already names e-Boekhouden as a bridge integriq owns, with shillinq consuming it by slug (ADR-022): shillinq must not carry its own HTTP client to the vendor.
- The XAF route stays the way to take the opening balance. The live source carries everything after it.

## Ground truth: the vendor API (checked 19 Dec 2026)

All endpoints below are taken from e-Boekhouden.nl's own OpenAPI 3.1 document, `e-Boekhouden API v1`, served at <https://api.e-boekhouden.nl/openapi/v1.json> and rendered at <https://api.e-boekhouden.nl/scalar/>. Nothing here is guessed; anything the document does not state is an open question in `design.md`.

| What | Endpoint | Notes |
|---|---|---|
| Start a session | `POST /v1/session` body `{accessToken, source}` | returns `{token, expiresIn}` (seconds). The API token is created by the account holder under the account settings and is only ever sent in this body. |
| End a session | `DELETE /v1/session` | revokes the session token |
| Auth on every other call | `Authorization: Bearer <session token>` | |
| Ledger accounts (grootboekrekeningen) | `GET /v1/ledger`, `GET /v1/ledger/{id}` | list item `{id, code, description, category, group}`; `category` is one of `BAL, VW, AF6, AF19, AFOVERIG, VOOR, BTWRC, FIN, DEB, CRED` |
| Ledger balances | `GET /v1/ledger/balances?from=&to=&costCenterId=` | `{code, type, balance}` per ledger; `to` is inclusive; with `from` the balance is the movement over the range |
| Relations (relaties) | `GET /v1/relation`, `GET /v1/relation/{id}` | list item `{id, type (B/P), code}`; detail adds name, address, e-mail, `vatNumber`, `companyRegistrationNumber`, `iban`, … |
| Mutations (journal) | `GET /v1/mutation`, `GET /v1/mutation/{id}` | list item `{id, type, date, invoiceNumber, ledgerId, amount, entryNumber}`; detail adds `description, relationId, inExVat, rows[{ledgerId, vatCode, vatAmount, costCenterId, amount, description, invoiceNumber, relationId}], vat[{vatCode, amount}]` |
| Mutation types | enum `1..7` | 1 invoice received, 2 invoice sent, 3 invoice payment received, 4 invoice payment sent, 5 money received, 6 money sent, 7 general journal entry |
| Outstanding invoices | `GET /v1/mutation/invoice/outstanding` | the open items the XAF lacks |
| Invoices | `GET /v1/invoice`, `GET /v1/invoice/{id}` | |
| Articles | `GET /v1/product`, `GET /v1/product/groups` | |
| Paging | `limit` (default 100, 1..2000), `offset` | on every list endpoint |
| Filters | `?param[gt]=`, `[gte]`, `[lt]`, `[lte]`, `[range]=a,b` on `filter-int64` and `filter-date` parameters | `GET /v1/mutation` filters on `id` (int64) and `date` |
| Rate limit | `429` with code `API_001` and a `Retry-After` header (seconds) | the document gives no fixed quota |

The older SOAP web service (shown in the account as "API/SOAP (oud)") is not used. The OpenAPI document does not say when it will be retired; the REST API is the one the vendor documents today, so this change does not touch SOAP.

## What Changes

- **A generic accounting-source contract** (`AccountingSourceInterface`): ledger accounts, relations, mutations after a cursor, ledger balances for a period, and open items. Its output is the normalised exchange shape shillinq's `AuditfileParser` already produces (`ledgerAccounts`, `relations`, `journals`, `findings`), so a file import and a live pull of the same book yield the same records.
- **An e-Boekhouden adapter** under `lib/Service/Adapter/Saas/Accounting/EBoekhouden/`: session login, paging, the `id[gt]` cursor, `Retry-After` back-off, and a method allowlist that refuses anything but `GET` plus the session `POST`/`DELETE`.
- **Credentials** in integriq's credential store (OpenRegister's broker), entered by an administrator on the connection settings screen: one inject-only API token per administration.
- **A source template** `eboekhouden` with the base URL `https://api.e-boekhouden.nl/` and no value of any organisation.
- **A reconciliation report**: trial balance per period, e-Boekhouden's `GET /v1/ledger/balances` against shillinq's ledger totals for the same codes.

## Capabilities

### New Capabilities

- `accounting-source`

### Modified Capabilities

- `saas-productivity-connectors`: the e-Boekhouden bridge is read-only and goes through the accounting-source contract.

## Impact

- New code under `lib/Service/Adapter/Saas/Accounting/`, a source-template seed fragment, fixtures under `tests/fixtures/eboekhouden/` built from the documented response shapes.
- shillinq: a companion change (`accounting-source-import`) lets an import batch take its staged structure from an accounting source instead of a file, and adds the reconciliation screen. The XAF route is unchanged.
- A connection settings screen: drawn on identity.conduction.nl/screens before it is built.
- **Risk**: e-Boekhouden mutations carry one counter-ledger (`ledgerId`) plus rows; turning a type 1–6 mutation into balanced double-entry lines depends on sign rules the document does not spell out. Task 1.2 records them from a test administration; until then the reconciliation report is what catches a wrong sign.
