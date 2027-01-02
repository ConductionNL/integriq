# A past OpenBesluitvorming meeting arrives as closed

## Why

The OpenBesluitvorming meeting import gives every meeting that is not cancelled
the lifecycle `scheduled`. The bulk export holds years of history, so a first
import fills decidesk with hundreds of old meetings that all look upcoming. A
griffier then has to close each one by hand before the meeting list means
anything.

## What changes

- The mapping `Mapping-OpenBesluitvorming Meeting to Meeting` sets the lifecycle
  `closed` when the meeting's end date, or else its start date, lies before the
  moment of the import.
- A cancelled meeting stays `cancelled`, also when it lies in the past. A
  meeting without dates, a future meeting and a meeting that has started but not
  ended stay `scheduled`.
- The mapping's version goes to 0.0.2, so a re-import picks it up.

## Out of scope

- Closing a meeting that was imported earlier as `scheduled` and has since
  taken place. The next sync run of that meeting updates it through the same
  mapping; no separate job is added.
- The iBabs and Notubiz meeting mappings.

## Impact

- `configurations/decidesk-ris-import/mappings/Mapping-OpenBesluitvorming Meeting to Meeting-v0.0.1.json`
- `tests/Unit/Configuration/DecideskRisImportBundleTest.php`
- Story: ConductionNL/integriq#5606
