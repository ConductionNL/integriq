# sync-fetch-honours-source-mock

## Why

A source can be put in mock mode (`configuration.mock: true` with a canned
`configuration.mockResponse`): the registry gateway, the case-system, mailbox,
messaging and Teams adapters and the outbound pre-check already answer from it
without a request leaving the instance. The synchronization fetch did not. A
synchronization over a mock source still called the source's real `location`, so
a synchronization could not be shown working without the upstream system, and the
source-owned-records scenarios (a record the source stopped carrying is ended or
flagged, not erased) could not be run on a test instance at all.

Decided by the coordinator on Ruben's behalf, 30 Nov 2026 03:04Z (FINISH-ORDER.md
DECISIONS, option a): the synchronization fetch honours a source's mock
configuration, opt-in, with a spec delta to source-management and no e2e
exclusion.

## What changes

- `SynchronizationService` answers the fetch of a mock-mode source from
  `configuration.mockResponse` as one page with HTTP 200: no request is made, no
  pagination follows, and the answer is not written to the call log (no call was
  made). Everything after the fetch (results position, mapping, contracts, the
  disappearance policy) runs as for a live source.
- `mockResponse` may be an object, a list or a JSON string. An empty canned list
  is an empty page, not a failed one, so a source that stopped carrying every
  record reads as exactly that.
- A source without the flag, or with it set to false, is fetched as before.

Found while running the source-owned-records e2e live on the same day, and fixed
in the same pull request because the scenarios cannot pass without them:

- The `synchronization_contract` schema (1.1.0 to 1.2.0) declares the fields the
  disappearance policy writes (`absentAtSource`, `sourceAbsentSince`, `endedAt`)
  and the field ownership reads (`sourceLastSeen`). OpenRegister discards
  undeclared properties on save, so markEnded and keepAndFlag never stuck on the
  contract (REQ-SOR-003).
- `RecordOwnershipService` finds a contract's synchronization by its OpenRegister
  id. It matched a `uuid` property, which OpenRegister does not keep from an
  object's body, so every synchronization made through the API or the UI read as
  `local` (REQ-SOR-006).

## Out of scope

- Turning mock mode on for any shipped source; that stays an operator choice.
