# Design: flow-mapping-functions-and-sync-nodes

The why is the plan's design D1 to D3 (`integrations-as-flow-configuration`). This file records the choices made while building.

## D1. Pure functions get their own runtime

`MappingRuntime` is marked "do not add functions here". The new pure functions live in `MappingTransformRuntime`, which needs no service. The registration listener contributes them before it builds the service-backed runtime, so they stay available when that build fails.

## D2. Format converters

`FormatConverter` declares its pair (`sourceFormat()`, `targetFormat()`) and `convert(value)`. `FormatConverterRegistry` keys converters by pair, compares names case-insensitively, returns the value untouched when both formats are the same, and names the pair and the known pairs when it has no converter. The ADF converters are copies of the JiraTempoSync classes with the method renamed to `convert`; the parity test proves the output equal.

## D3. Text and quantity helpers

- `textChunks(text, size = 990, labelFormat = '({n}/{N}) ')`: the `CommentParts` cut (last newline or space past half the size, whitespace at the cut dropped). A text that fits in one part comes back unlabelled. Jira only marks a comment truncated past 1,000 characters, so every case `CommentParts` splits gives two or more parts, where both label.
- `splitQuantity(total, cap, decimals = 2, minimum = 0)`: ceil(total / cap) parts, largest remainder to the earliest parts. `minimum` reproduces the worklog mapper's floor of one cent per part. A part that is a whole number comes back as an integer, as PHP divides; the worklog mapper does the same.
- `sortBy(list, path, type = 'value', direction = 'asc')`: stable; `type` `date` orders across offsets as `JiraCaseStatus` does, `number` compares numerically.
- `dedupeConsecutive(list, path)`: drops an item whose value equals that of the item kept before it, as the status history does.

## D4. Content scrub as a guard profile

`ScrubProfile` names the detectors to run, the finding types to keep, the types whose value is redacted wherever it occurs once one occurrence qualifies, and the person-context words. `OutboundContentGuard::scrub(text, profile)` runs it without the publish log line; `check()` is `scrub()` with the default profile plus that log line. Type filtering happens before overlapping spans merge, so a dropped type never widens a kept span.

The private-mode scrub as configuration:

```json
{
  "detectors": ["keyMaterial", "secret", "personalData"],
  "types": ["private_key", "certificate", "ssh_key", "der_blob", "connection_string", "basic_auth_url", "jwt", "password", "high_entropy_token", "bsn", "iban", "birthdate"],
  "everyOccurrence": ["bsn", "birthdate"],
  "personContext": ["geboren", "geboortedatum", "geb.", "geboortedag", "overleden op", "datum overlijden", "in dienst per", "uit dienst per", "einddatum contract", "startdatum contract"]
}
```

Two rules the Scrub copy had and the guard lacked move into the guard itself, because both detectors claim the same importer source: a run touching a letter is never a BSN, and `ms)` is a non-BSN context word. The birthdate rule moves out of `PersonalDataDetector` into `PersonalDateDetector`, which takes the person-context words; the `personalData` detector name runs both, in the same order as before.

The node is side-effect free (`IFlowSideEffectFree`), so a dry run executes it.

## D5. Contract merge

`FieldMerge` is `FieldReconciler` with the sides named source and target (issue is source, case is target), times that may be numbers or date strings, a `direction`, and the conflict type `sync.conflict`. A tie goes to the source, as `FieldReconciler` gives it to the issue.

The node reads `fieldHashes` from the contract stamp at `contractPath` (default `contract`), else reads the contract by its `contractUuid`. It writes `_merge` with `outcome` (`unchanged`, `toTarget`, `toSource` or `both`), `toTarget`, `toSource`, `conflicts` and `fieldHashes` (the hash of each field's agreed value, for contract-commit to store), and puts each conflict on the audit trail of the object at `auditObjectPath` (default `contract.targetId`). A one-way `direction` keeps a write to the other side as unchanged, conflict included.

## D6. Node ids

New node types start on `integriq.*`, as the plan names them. The existing ones stay frozen on `openconnector.*`.
