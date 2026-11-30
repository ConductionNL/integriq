# Tasks: call-log-replay-is-a-new-row

- [x] `CallRecorder::recordReplay()` writes the replay's row through `record()` (`replayOf`, attempt, request, response, status, mapping version, dead-letter ref); `CallReplayService::replaysOf()` reads a call's replay rows, the filter checked.
- [x] `CallReplayService` records every sent and every undeliverable replay through `recordReplay()`; the answer names the new row (`replay`).
- [x] Exhaustion counts the call's attempts, its replay rows and the attempt being recorded; the dead-letter entry is written first and the replay row carries it; a dead-lettered call is not dead-lettered again.
- [x] `call_log` 1.2.0 declares `replayOf` and `deadLetterRef` (en/nl catalogue keys, `npm run l10n:build`).
- [x] PHPUnit `CallReplayServiceTest` updated to the new row (the replayed row is asserted unchanged); golden `call-replay-outcomes.json` regenerated with the replay row and reviewed.
- [x] e2e `outbound-call-log.spec.ts`: a replay is a new record linked to the call, the first one untouched; run live: 8 passed.
