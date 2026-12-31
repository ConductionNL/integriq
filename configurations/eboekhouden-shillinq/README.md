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
2. reads the relations, and the detail (`GET /v1/relation/{id}`) of each relation that is new or
   changed against the pull's `known`;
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
- **The mutation page size is a run input, or the caller's.** Pass `pageLimit` in the run's input
  (for example 25 for a dry run) to read a smaller page. A pull from shillinq carries the import
  batch's `pageLimit` on `context.pull`, and the flow uses that when the run input has none.
  Without either the page holds 2000 mutations. The ledgers and relations keep their own page
  size of 2000.
- **The flow needs `context.pull`.** Started directly, without the pull command, it ends as a
  failed run that says so, before it reads its settings or calls the source.
- **A mutation without an entry number keeps its id.** e-Boekhouden answers `entryNumber` as an
  empty string for most mutations; the transaction id is then the mutation `id`.
- **Only a batch's first page reads the relations.** A later page carries `masterData` false: it
  reads the ledger list for the codes its mutations need, but maps no ledger and reads no relation
  or relation detail.
- **A relation's detail is read only when it is new or changed.** The caller hands what it holds
  as `known` (source reference => `listHash`, the hash of the list item each answered relation
  carries); a relation whose list item hashes the same is left out of the answer, every other one
  has its detail read. Without `known` every relation is read.

## First run, for an operator

The first read of a live administration is one small page, checked by hand:

1. **Link the connection.** In integriq, App connections, Add integration: link shillinq's
   accounting-source connection to the `eboekhouden-api` source. Enable the source first. A
   disabled source links as `disabled` and is not called; enabling it and choosing Check gives
   the real probe.
   Set the administration id on the source: `configuration.pullSettings.administration` (the id
   of the e-Boekhouden administration the token opens). Every source reference carries it, and
   the pull flow ends at `no-administration`, before any call, when it is missing.
2. **Create a bounded batch** in shillinq: an ImportBatch with `sourceKind` `accounting-source`,
   `sourceConnection` the connection's key, the period, `pageLimit` 25, and `sourceCursor` the
   mutation id to start after (0 starts at the oldest mutation ever booked). The batch reads one
   page and stops; it reports itself incomplete when the source holds more.
3. **Stage it and check the call log.** In OpenRegister, the flow run of `eboekhouden-pull`
   shows every step. In integriq, the source's call log lists each call: the session login,
   GETs only, and the closing `DELETE /v1/session`. A non-GET call other than the declared
   session calls must not appear; if one does, stop and report it.
4. **Read the staged batch** (dry run): the ledgers, relations and at most 25 transactions, with
   their findings. Only then run a larger batch, starting at the cursor the first one reached.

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
