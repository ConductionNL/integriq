---
kind: code
depends_on: []
---

# Proposal: flow-mapping-functions-and-sync-nodes

## Summary

Work package 4 of the approved plan `integrations-as-flow-configuration` (integriq PR #4983). It turns five pieces of the Jira/Tempo and GitHub sync code into generic mapping functions and flow nodes, so the provider syncs can become configuration packages that run as OpenRegister flows. It closes gaps G-I5, G-I6, G-I8, G-I9 and G-I11 of that plan's design D3.

## Why

The Jira/Tempo sync (`lib/Service/JiraTempoSync/**`) and the GitHub issue sync (`lib/Service/IssueTrackerSync/**`) hold logic that any sync needs but that only those two classes can use: deterministic ids, ADF conversion, comment splitting, worklog splitting, the private-mode scrub and the two-way field merge. A configuration package cannot reach any of it. The plan moves each piece into a generic function or node named by what it does, with the provider values left to configuration.

## What this change builds

1. **`uuidFor(name, namespace)`** (G-I5): the existing mapping function takes an optional namespace: a uuid, or `url` or `dns` for the RFC 4122 namespaces. `uuidFor('jira:case:' ~ id, 'url')` gives the id `JiraIds` gives.
2. **`convertFormat(value, from, to)`** (G-I6): a registry of document format converters. The first pairs are `adf` to `markdown` and `adf` to `text`, moved from `JiraTempoSync/AdfMarkdown`, `AdfText` and `AdfScalar` into `lib/Twig/Format/`. Another format joins by registering its converter.
3. **`textChunks`, `splitQuantity`, `sortBy`, `dedupeConsecutive`** (G-I8): pure mapping functions. `textChunks` is the comment split of `CommentParts`, `splitQuantity` the worklog split of `TempoWorklogMapper`.
4. **`integriq.content-scrub`** (G-I9): a flow node over the outbound content guard's detectors, in mode `report`, `redact` or `block`. The guard takes a scrub profile (detectors, finding types, values redacted at every occurrence, person-context words), so the private-mode scrub of `JiraTempoSync/Scrub` is configuration. The two BSN rules only the Scrub copy had move into the guard.
5. **`integriq.contract-merge`** (G-I11): a flow node that merges a source record and its target per field against the contract's `fieldHashes`, ported from `IssueTrackerSync/FieldReconciler`. A conflict goes on the target's audit trail as `sync.conflict`.

## Out of scope

- The contract fields `lastError`, `lastErrorAt`, `note` and `fieldHashes` and contract-commit writing them (WP3, G-I7). The merge node reads `fieldHashes` from the contract stamp or the contract and returns the new hashes; storing them is WP3's.
- Deleting the JiraTempoSync and IssueTrackerSync classes. They stay until the parity gate (WP6) passes and go in WP7, together with the parity tests that compare them with the generic code.
- The configuration packages that use these functions and nodes (WP6).

## Impact

- New: `lib/Twig/Format/*`, `lib/Twig/MappingTransformRuntime.php`, `lib/Service/OutboundContentGuard/ScrubProfile.php`, `lib/Service/OutboundContentGuard/PersonalDateDetector.php`, `lib/Service/Synchronization/FieldMerge.php`, `lib/Flow/ContentScrubNode.php`, `lib/Flow/ContractMergeNode.php`.
- Changed: `MappingRuntime::uuidFor` (optional namespace, default unchanged), `MappingFunctionRegistrationListener` (registers the pure functions), `OutboundContentGuard` (profile-driven `scrub()`; `check()` unchanged apart from the two ported BSN rules), `PersonalDataDetector` (ported BSN rules; birthdates moved to the new `PersonalDateDetector`, whose person-context words are configurable), `FlowNodeListener`, `FlowNodeIds`.
- The guard's publish check flags slightly less: a nine-digit run glued to a letter is no BSN even after a BSN keyword, and `ms)` before a run marks it as no BSN. Both rules come from the importer's scrubber.
