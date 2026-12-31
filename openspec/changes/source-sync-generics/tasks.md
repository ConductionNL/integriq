# Tasks: source-sync-generics

- [x] 1 Paging modes `bodyToken`, `linkHeader` and `nextPath`; the page cap gives an incomplete read (G-I1, G-I2)
- [x] 2 Next links relative to the source location, without a repeated version path
- [x] 3 `cursorOverlap`, `backfillFrom`, `{{ cursorDate }}` and `{{ retryOriginIds }}` (G-I3, G-I4)
- [x] 4 Contract `lastError`, `lastErrorAt`, `note`, `fieldHashes`; contract-commit writes them on failure too; contract-match never skips a failed record; contracts page column (G-I7)
- [x] 5 `probeSteps` in the connection test (G-I14, on top of integriq#4979)
- [x] 5b A probe step with an empty `{{ source.<path> }}` setting is not called and names the setting (iafc item 30)
- [x] 6 `pace.remainingHeader`, `pace.resetHeader`, `pace.minRemaining` (G-I15)
- [x] 7 Configuration export and import carry flows (G-I16)
- [x] 8 source-paginate reports each source page in its step trace
