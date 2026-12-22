# source-sync-generics

## Why

The Jira, Tempo and GitHub syncs move from provider code to flow configuration
(plan `integrations-as-flow-configuration`, work package 3). A configuration package can
only replace that code when the source and synchronization objects can express what the
code did by hand: token paging, Link-header paging, an overlapping cursor, a retry list for
records that failed, a contract that remembers why a write failed, a probe of more than one
endpoint, a pause on the source's own rate-limit headers, and an export that carries the
flows. This change adds those capabilities. Every one is generic: nothing in it names Jira,
Tempo or GitHub.

## What changes

- **Paging (G-I1, G-I2).** `sourceConfig.paginationMode: bodyToken` reads a page token from
  the answer (`pageTokenPath`, default `nextPageToken`) and sends it as `pageTokenParam`, in
  the query or, with `paginationIn: body`, in the JSON body. `lastPagePath` (default
  `isLast`) ends the read, and so does a missing or repeated token.
  `paginationMode: linkHeader` follows the `Link` header's `rel="next"`, only while it stays
  under the source location; a link elsewhere ends the read as incomplete. `nextPath` names
  where an answer carries its next URL (`metadata.next`). These modes read one page at a
  time and never fetch ahead by page number. The page cap still marks the read incomplete.
- **Version path (side finding).** A next link that repeats the location's own path
  (`/4/worklogs` under `https://api.tempo.io/4`), or differs only in host casing or a default
  port, is made relative to the location before it is joined, so the version is not sent
  twice.
- **Cursor (G-I3).** `cursorOverlap` (ISO 8601 duration) is subtracted from a stored date
  cursor; `backfillFrom` is the first run's cursor. Templates get `{{ cursor }}` (a string)
  and `{{ cursorDate }}` (a date for Twig's `date` filter). An unreadable overlap stops the
  run.
- **Retry ids (G-I4).** `{{ retryOriginIds }}` lists the origin ids whose contract carries a
  `lastError`, at most `retryOriginIdsLimit` (default 200). The contracts are read only when
  a template names the variable.
- **Contract (G-I7).** The contract schema declares `lastError`, `lastErrorAt`, `note` and
  `fieldHashes`. contract-commit writes `lastError` and `lastErrorAt` for an item an earlier
  step failed on, without any hash, and clears both on the next successful write. It stores
  `note` and `fieldHashes` from the decision block or from the new `notePosition` and
  `fieldHashesPosition` paths. contract-match never skips a contract with a `lastError` and
  hands the stored `fieldHashes` on in the decision. The contracts page shows `lastError`.
- **Probe steps (G-I14).** `configuration.probeSteps` lists probes, each with endpoint,
  method and `bodyHas`; the connection test passes only when all pass and names the step
  that did not. The single `probeEndpoint`/`probeExpect` probe (integriq#4979) is unchanged.
- **Rate-limit pause (G-I15).** `pace.remainingHeader`, `pace.resetHeader` and
  `pace.minRemaining` read the source's budget from its headers (a Unix time, seconds from
  now, or a date; `Retry-After` counts as spent). Below the minimum, calls wait for the
  reset, and a background run beyond its longest wait stops and resumes later.
- **Flows in the configuration (G-I16).** `integriq:config:export` writes `flows/` with the
  OpenRegister flows whose nodes reference the configuration's entities, references as
  slugs. Import resolves them to the instance's ids, matches an existing flow by app and
  name, and creates a new one disabled.
- **Page trace.** source-paginate lists each source page it read (number, endpoint, object
  count, failure) in its step report.

G-I17 (template credential link, username field) shipped with integriq#4979 and the
`jira-cloud` template; this change builds on it.

## Out of scope

The flow engine's page-at-a-time iteration (plan D8.2) is an OpenRegister change. Until it
lands, source-paginate still reads every page before it emits items.
