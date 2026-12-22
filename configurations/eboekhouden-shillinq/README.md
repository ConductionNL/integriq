# e-Boekhouden to shillinq (read-only)

Design: `openspec/changes/eboekhouden-shillinq-package/`. Built: the generic pull listener
(task 1b), the source's `session-login` authentication (D3, REQ-SLG-001: the engine logs in
through the declared `POST /v1/session`, after the read-only guard has let that call through),
the mappings (task 4) and the pull flow (task 5). There is deliberately no
`integriq-configuration.json` yet: the package is imported only after the order below.

## What it does

shillinq's import batch (`sourceKind: accounting-source`) asks integriq for one page at a
time. integriq runs the flow the source names in `configuration.pullFlow`,
`flows/eboekhouden-pull.json`, which:

1. reads the ledgers (`GET /v1/ledger`, paged by `offset`, `limit` 2000) and maps each to a
   ledger account (`VW` is profit and loss, the rest balance);
2. reads the relations and each relation's detail (`GET /v1/relation/{id}`);
3. reads one page of mutations after the cursor (`GET /v1/mutation?id[gt]=<cursor>`), each
   detail in id order (`GET /v1/mutation/{id}`), maps it to a transaction and adds its
   findings (`sign-rule-unverified` for the provisional debit/credit side of types 1 to 6,
   `unbalanced-mutation` when the rows do not add up; never dropped);
4. reads the period balances (`GET /v1/ledger/balances?from=&to=`);
5. answers with one item carrying `answer` (ledgerAccounts, relations, mutations, findings,
   balances, nextCursor, complete), then calls the declared `DELETE /v1/session`.

An empty list takes a route that sets it empty, so a pull with nothing new still answers.

Two things to know before a first pull:

- **Cursor 0 reads the oldest mutations.** The pull reads the mutations after its cursor in id
  order, so a pull that starts at cursor 0 begins at the first mutation ever booked: it is a full
  backfill, page by page. Start from a later cursor to skip history.
- **The balances endpoint returns every ledger for the period**, whatever the page limit: the
  page limit bounds the mutation page only.
- **The mutation page size is a run input.** Pass `pageLimit` in the run's input (for example 25
  for a dry run) to read a smaller page; without it the page holds 2000 mutations. The ledgers and
  relations keep their own page size of 2000.

## Read-only is a hard requirement

The token for this package opens Conduction's LIVE administration. A single write changes
real books. So:

- The source ships with `readOnly: true` and declares only `POST /v1/session` and
  `DELETE /v1/session`. The call engine refuses every other non-GET call before it is
  built, whatever a flow, a synchronization or the call configuration asks
  (integriq#5018, requirement REQ-ROG-001). Never turn `readOnly` off.
- Use the token only on an integriq that has that guard (check the source page shows
  Read-only, or that `readOnly` is in the source schema).
- The token lives only in the credential broker of Ruben's local Nextcloud, as the
  organisation credential `eboekhouden-api-token` (provider `generic-apikey`, allowedApps
  integriq). It is never pasted in a chat, a repository or a cloud environment.

## Order

1. integriq#5018, the read-only guard, merged after the coordinator read its code.
2. This package, merged after the Jira/GitHub programme PRs (lane `iafc-merge-train`).
3. The first live read on the laptop only, after Ruben's go.
