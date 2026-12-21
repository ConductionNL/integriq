# Synchronizations

## Overview

A **Synchronization** defines a complete data flow between a source system and a target system. The synchronization engine reads objects from a configured source (via `CallService`), applies a mapping, detects changes via hash comparison, and writes the transformed result to a target (OpenRegister schema or another source). Per-object state is stored in **SynchronizationContracts**.

## Synchronization Configuration

### Source Configuration

| Field | Description |
|-------|-------------|
| `sourceId` | ID of the Source to fetch data from |
| `sourceEndpoint` | Path appended to the source base URL |
| `sourceType` | `api` or other supported types |
| `resultsPosition` | Where objects live in the response: `_root`, dot-notation (e.g. `data.items`), or auto-detected common keys (`items`, `results`, `result`) |
| `sourceIdField` | Path to the unique ID field in each source object |
| `query` | Query parameters added to every page fetched, as name/value pairs. A parameter with the same name as one on the source replaces it. Set under **Query parameters** in the editor |
| `headers` | Headers sent with every page fetched, as name/value pairs. A header with the same name as one on the source replaces it (names compared case-insensitively). Set under **Headers** in the editor |
| `paginationQuery` | Query parameter name for page-based pagination |
| `usesPagination` | Set to `"false"` if the source does not paginate (default: auto-detect) |
| `conditions` | JSON Logic expression to filter which objects to sync |
| `restrictDeletion` | If `true`, only delete objects whose origin ID appeared in the most recent source response |

### Target Configuration

| Field | Description |
|-------|-------------|
| `targetType` | `register/schema` (OpenRegister) or source-based target |
| `targetId` | Register ID for `register/schema` targets |
| `targetSchema` | Schema ID for `register/schema` targets |
| `targetSourceId` | Source ID for source-based targets |
| `targetMapping` | Mapping ID for outgoing data transformation |
| `idInRequestBody` | Key to inject the target object ID into the request body (for targets that require it) |

### Mapping

| Field | Description |
|-------|-------------|
| `mappingId` | Mapping applied to inbound data before writing to target |

## Process Flow

```
1. Fetch all pages from source (pagination handled automatically)
2. For each source object:
   a. Compute origin hash (SHA256 of source JSON)
   b. Look up or create SynchronizationContract
   c. Skip if: origin hash unchanged AND sync config unchanged AND target exists
   d. Apply mapping (source → target schema)
   e. Write to target (POST create or PUT/PATCH update)
   f. Update contract: targetId, targetHash, sourceLastChecked
3. For objects in contracts but absent from source response:
   a. Mark as deleted in target (DELETE) unless restrictDeletion applies
   b. Update contract status
4. Write SynchronizationLog entry with result summary
```

## Change Detection

The synchronization engine skips updates when all of the following are true:

1. Origin hash matches the stored hash in the contract (source object unchanged)
2. The synchronization configuration has not been updated since the last check
3. The source-target mapping (if used) has not been updated since the last check
4. The target ID and target hash exist in the contract (object not deleted from target)
5. `force` parameter is not set

This prevents unnecessary API calls and database writes on unchanged data.

## SynchronizationContracts

A **SynchronizationContract** tracks the state of a single synchronized object:

| Field | Description |
|-------|-------------|
| `synchronizationId` | Parent synchronization |
| `originId` | Unique ID of the object in the source system |
| `targetId` | Unique ID of the object in the target system |
| `originHash` | SHA256 of the last-seen source object |
| `targetHash` | SHA256 of the last-written target object |
| `sourceLastChecked` | Timestamp of the last check against the source |
| `targetLastChecked` | Timestamp of the last write to the target |

The engine stores a contract under the synchronization's uuid; a flow step stores it under the reference it names, usually the slug. Every lookup searches under both. A slug only counts when OpenRegister returns this synchronization for it, and the answer is read again every five minutes, so a renamed slug is picked up. When two synchronizations share a slug, it leads to neither: the contracts a flow stored under that slug are then not found by the engine or a sweep, and a warning is logged. Give every synchronization its own slug.

## Sub-Object Support

Related or nested objects inside a parent can be synchronized with their own contracts. Configure `subObjects` in the source configuration with the path to each sub-object and its own synchronization reference. The engine finds and updates existing contracts for sub-objects rather than duplicating them.

To enable sub-object deduplication, map an `originId` field in the sub-object's mapping so the engine can locate the existing contract.

## Pagination

Integriq handles pagination automatically:

- Detects `next` link in response for cursor-based pagination
- Supports page-number-based pagination via `paginationQuery`
- Respects a maximum of 50 pages per run (safety limit, configurable)
- Set `usesPagination: "false"` to disable pagination for sources that return all results in one response

## XML Support

Sources returning XML are automatically parsed into JSON before mapping. Attribute values are preserved using the `@attributes` convention.

## Force and Test Modes

| Mode | Behavior |
|------|----------|
| `force: true` | Skip change detection; update all objects regardless of hash |
| `test: true` | Run through the full flow but write nothing: no target objects, no contracts, no Source, and no change to the synchronization itself (including `targetLastSynced`); deletion cleanup is skipped entirely |

## Deletion Safety Guards

The cleanup pass that garbage-collects target objects no longer present in the source is gated by these safety guards (spec REQ-009/REQ-010/REQ-011, change `sync-safety-guardrails`):

- **Fetch completeness**: when a run's fetch did not complete (a page returned a non-2xx response, the source rate-limited with HTTP 429, or the pagination safety cap was reached while more pages remained), the deletion pass is skipped for that run. A warning is logged and a `SynchronizationDeletionGuardedEvent` is dispatched.
- **Deletion ratio**: when a complete fetch would still delete more than `sourceConfig.deletionRatioThreshold` (float 0.0–1.0, default `0.10` = 10%) of the source objects the synchronization has contracts for, the deletion pass aborts, logs a warning, and dispatches the same event. A source object counts once, however many contracts it has. For sources that legitimately shrink a lot, either raise the per-synchronization threshold or re-run with the explicit `forceDeletion: true` request parameter on `POST .../synchronizations/{id}/run` — a deliberate, auditable one-off override. `forceDeletion` is distinct from `force` (which only bypasses unchanged-hash skipping and is set automatically by event-driven re-syncs); it never bypasses the fetch-completeness guard. On a synchronization that requires approval, a forced run pauses like any other: its approval request lists the removals the override allows and records `forceDeletion`, and an approve runs with the same override. Only the accept of that request applies it, and only when the request carries the fingerprint of its preview; a scheduled run never takes the override over from an approval. An approval given without the override does not let a forced run delete past the guard.
- **Duplicates**: a source object that is still in the source can have two target objects, for example when both a flow and the engine wrote it. The second one is cleaned up only when both really exist in the target register and schema. A sub-object is never a duplicate. Otherwise it stays, `forceDeletion` or not, and a warning is logged.

Additionally, an ad-hoc `source` location passed to the run endpoint that matches no configured Source now resolves to a transient, in-memory source for that call only — it is no longer silently persisted as a new, enabled Source object.

## Logging

Each synchronization run writes a **SynchronizationLog** entry with:

- Run start and end timestamps
- Number of objects processed, created, updated, deleted, skipped
- Error details per failed object
- Overall result (`success`, `warning`, `error`)

Log retention is configurable per synchronization (success retention, error retention, error contract retention).

## Implementation

- `lib/Service/SynchronizationService.php` — Core sync engine, pagination, change detection
- `lib/Controller/SynchronizationsController.php` — REST CRUD API
- `lib/Controller/SynchronizationContractsController.php` — Contract management API
- `lib/Db/Synchronization.php` — Synchronization entity
- `lib/Db/SynchronizationContract.php` — Contract entity
- `lib/Db/SynchronizationLog.php` — Log entity
- `lib/Db/SynchronizationContractMapper.php` — Contract mapper
- `lib/Db/SynchronizationLogMapper.php` — Log mapper
