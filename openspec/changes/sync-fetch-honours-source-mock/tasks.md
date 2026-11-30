# Tasks: sync-fetch-honours-source-mock

- [x] `SynchronizationService::mockedSourceAnswer()`: the canned answer as the call log a page reads; `pageCallLog()` returns it instead of calling, `fetchAllPages()` reads a mock source as one page.
- [x] PHPUnit `SynchronizationMockSourceFetchTest`: canned records without a call, an empty canned list is an empty page, a JSON-string body, a live source still calls out.
- [x] `synchronization_contract` 1.2.0 declares `absentAtSource`, `sourceAbsentSince`, `endedAt`, `sourceLastSeen` (en/nl catalogue keys added).
- [x] `RecordOwnershipService::findSynchronization()` reads the synchronization by its OpenRegister id, the `uuid` match kept as a fallback; PHPUnit for the id read and a failed id read in strict mode.
- [x] e2e `source-owned-records.spec.ts` makes its own directory register and schema (integriq's register carries no contact schema) and passes register and schema to the ownership calls; run live: 6 passed.
