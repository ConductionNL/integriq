# call-log-replay-is-a-new-row

## Why

The `call_log` schema is append-only: OpenRegister refuses every update to a
row (`SCHEMA_APPEND_ONLY`). A replay appended its attempt to the replayed row,
so every replay failed on a live instance with "update operations are not
permitted", nothing was recorded, and a call could never be dead-lettered by a
replay either (marking the row was an update too). The e2e
`outbound-call-log.spec.ts` replay scenarios were red for that reason.

Decided by the coordinator on Ruben's behalf, 29 Nov 2026 23:40Z (FINISH-ORDER.md
DECISIONS, option a): a replay writes a new call_log row linked by `replayOf`;
the audit log stays append-only.

## What changes

- A replay writes a row of its own through the same `CallRecorder::record()` a
  first call goes through (redaction, the body window, masking): `replayOf` names
  the call it replays, and the row carries the replay's attempt, request,
  response, status, the mapping version it ran under and who replayed it. The
  replayed row is never written again.
- A dispatch that never reached the partner is recorded the same way, as a
  replay row with status 0.
- Exhaustion counts the call's attempts, its replay rows and the attempt being
  recorded. When that uses up the retry policy, the dead-letter entry is written
  first and the replay row is born `deadLettered` with its `deadLetterRef`; a
  call whose row or any replay row is dead-lettered is not dead-lettered again.
- `call_log` 1.3.0 declares `replayOf` and `deadLetterRef` in the `outbound-call-log-replay-row` register fragment (en/nl catalogue keys).
- REQ-OCD-009: `replayRequest` is no longer removed from the call when a replay
  succeeds (that would be an update); it goes when the record's retention ends.
  A replay's row is written like any call: a failed replay keeps the request it
  sent, a successful one carries none.

## Out of scope

- The cleanup job of REQ-OCD-009 strips bodies from existing rows, which is an
  update the append-only schema also refuses; not touched here.
