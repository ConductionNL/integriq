# Design: eboekhouden-shillinq-package

## D1 — Everything provider-specific is configuration

The vendor's facts (base URL `https://api.e-boekhouden.nl`, the endpoints, `limit` up to
2000, the `id[gt]` and `date[range]` filters, the session body
`{accessToken, source}`) live in `sources/eboekhouden-api.json`, the mappings and the
flows of the package. integriq gains no class with a provider name. Reason: Ruben's
decision of 21 Dec; the same engine then serves the next bookkeeping package (Exact,
Twinfield) without code.

## D2 — Read-only is enforced by the engine, not by the package

The package source sets `readOnly: true` and declares only `POST /v1/session` and
`DELETE /v1/session` in `readOnlyAllow`. The guard (integriq#5018) runs in
`CallService::prepareCall()` on the source as stored, after every method override, so an
admin who edits a flow after import still cannot write. The package README says the token
may only be used with the guard on; a package test asserts the shipped source has it.

## D3 — Session login goes through the engine

Neither existing login helper fits: `SignedJwtExchange` and `PassworkSession` call their
token endpoint with their own HTTP client, which the read-only guard never sees. The
generic capability is a source authentication type `session-login`:

- `login`: `{method, endpoint, body, tokenPath, expiresPath}`; the body is a template that
  may use the credential (`{{ credential.secret }}`);
- `send`: how the token is sent (`{header: "Authorization", prefix: ""}`);
- `logout`: `{method, endpoint}`, called at the end of a flow run;
- renew once on a 401 or when `expiresPath` has passed.

The login and logout are ordinary engine calls on the same source, so they pass the guard
only because they are declared. Checked (22 Dec): WP5's signed-exchange shapes
send their token request with their own HTTP client, so hosting `session-login` there would
leave the login outside the guard. Decided: a source `auth: "session-login"`, sent by
`SessionLoginSourceCall` inside the engine's send step. The logout is not called by the engine
on its own: the flow's last node calls the declared logout line, which the sender recognises,
sends with the token and forgets the session. The token lives in memory only (spec REQ-SLG-001).

## D4 — Rate limit: `pace`, not a retry change

`retryPolicy` retries a 429 with fixed or exponential backoff and ignores Retry-After. The
source's `pace` (sources-outbound-rate-limit-pacing) already treats a Retry-After answer as
a spent budget until then, for every worker. The package sets `pace` and a `retryPolicy`
with `maxAttempts: 2` on 429; no engine change.

## D5 — Hand-off to shillinq: answer shillinq's pull with a flow

shillinq#4059 is built (shillinq main, `lib/Service/Import/AccountingSourceReader.php`): an
`ImportBatch` with `sourceKind: accounting-source` names an integriq connection
(`sourceConnection`, `periodFrom`, `periodTo`, `sourceCursor`) and dispatches integriq's
typed command `OCA\Integriq\Event\AccountingSourcePullRequestedEvent` (ADR-041), page by
page; the answer is the `AuditfileParser` shape plus `sourceRef`, `balances` and
`nextCursor`. Dry-run, mapping, posting (`SourceRefLedger` idempotency) and the
reconciliation report run unchanged.

Decision: keep that contract and answer it with configuration. integriq's listener for the
event is generic (named by what it does, no provider): it resolves the connection slug to
the package's pull flow, runs it for the requested kind, period and cursor, and returns the
flow's output. The flow, not integriq code, knows e-Boekhouden. Rejected: object writes
into shillinq's register. They would bypass the batch pipeline shillinq already built and
tested (dry-run report, mapping confirmation, posting), and duplicate its idempotency.

To verify first: whether #4915's event class and listener can be kept as the generic part
with their provider names removed, and that each flow run stays inspectable (the listener
starts a normal flow run, not an in-process shortcut).

## D6 — Flows

- `eboekhouden-ledgers` and `eboekhouden-relations`: paginate, map, write (backfill and nightly).
- `eboekhouden-mutations`: cursor = highest mutation id written (`id[gt]`), `limit=2000`,
  in id order; a mutation whose rows do not balance is written with a finding, never dropped.
- `eboekhouden-balances`: per period, written beside shillinq's totals for the
  reconciliation report.
- `eboekhouden-backfill` (manual) and `eboekhouden-nightly` (schedule) chain the four.

## D7 — The open debit/credit question stays visible

The sign of mutation types 1–6 and the VAT split are not in the vendor document. The
mapping marks those mutations `sign-rule-unverified` for review instead of guessing; the
reconciliation report is the gate. Type 7 (memoriaal) maps row by row.
