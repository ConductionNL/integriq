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
only because they are declared. To check before building: whether WP5's signed-exchange
shapes in integriq can host `session-login` as a second exchange kind instead of a new type.

## D4 — Rate limit: `pace`, not a retry change

`retryPolicy` retries a 429 with fixed or exponential backoff and ignores Retry-After. The
source's `pace` (sources-outbound-rate-limit-pacing) already treats a Retry-After answer as
a spent budget until then, for every worker. The package sets `pace` and a `retryPolicy`
with `maxAttempts: 2` on 429; no engine change.

## D5 — Hand-off to shillinq: object writes into its import batches

shillinq#4059 (merged) defines source-staged import batches with `sourceRef` idempotency and
a reconciliation endpoint. The flows write the staged records as OpenRegister objects into
shillinq's register with `object-write` (`keep` on `sourceRef`, `compare` on the content
hash), one batch object per run. Chosen over the typed `AccountingSourcePullRequestedEvent`
because every write is then an inspectable flow-run item, a re-run writes nothing new, and
shillinq needs no listener code. To verify first: the batch and staged-record schema slugs in
shillinq's register on its working branch (`main-branch` in ConductionNL/.github
`fleet-apps.json`).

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
