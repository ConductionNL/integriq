---
status: done
retrofit: true
---

# Synchronization Engine

## Purpose

Synchronize data between Integriq and external systems, one direction per
synchronization (extern→intern pull, or intern→extern push), event-driven and on-demand, using the
ADR-005 Source → Synchronization → SynchronizationContract triad for incremental
change detection. Covers orchestration, source fetching with pagination and
rate-limiting, mapping/transformation, target writes with deduplication and
cascade, file handling, a sync-side rule pipeline, and the REST + ADR-019
integration surface that drives it.

This spec retroactively describes 97 existing methods across
`SynchronizationService`, two controllers, and the integration provider. It is a
behavioral retrofit — REQ language matches observed code, and the Notes sections
flag observed-but-suspicious behavior rather than silently correcting it.

## Requirements

### Requirement: Synchronization Management UI (REQ-UI-001)

Integriq MUST provide a Synchronizations section in its SPA where administrators
can browse, create, edit, and manage synchronization configurations and view their
contracts and logs.

#### Scenario: synchronizations list page mounts and shows content

- GIVEN an authenticated admin visits the integriq app
- WHEN they navigate to the Synchronizations section via the sidebar or direct URL
- THEN the Synchronizations index page renders inside the app-content area
- @e2e exclude the Synchronizations index page is retired (flow-native-synchronization 3.4): the manifest has no /synchronizations index route and the nav entry is gone (asserted in nav-and-index-pages.spec.ts), so a browser has no screen to drive

#### Scenario: Add Synchronization button opens the creation modal

- GIVEN the Synchronizations index page is loaded
- WHEN the user clicks the "Add Synchronization" button
- THEN a modal/dialog opens containing the synchronization creation form
- @e2e exclude the Add Synchronization button belonged to the retired Synchronizations index page (flow-native-synchronization 3.4); no screen carries it any more

#### Scenario: Synchronization contracts sub-page mounts

@e2e tests/e2e/spec-coverage/synchronization-engine.spec.ts
- GIVEN an authenticated admin
- WHEN they navigate to the Synchronization contracts page
- THEN the page mounts and renders the app-content area

#### Scenario: Synchronization logs sub-page mounts

@e2e tests/e2e/spec-coverage/synchronization-engine.spec.ts
- GIVEN an authenticated admin
- WHEN they navigate to the Synchronization logs page
- THEN the page mounts and renders the app-content area

### Requirement: Synchronization orchestration and direction routing (REQ-001)

The system SHALL run a synchronization given a `Synchronization` object,
selecting the direction from `sourceType`: when `sourceType` is `register/schema`
and an in-memory `$object` is supplied it pushes that object intern→extern; in
all other cases it pulls extern→intern. The orchestrator SHALL create a
`synchronization_log` object first (so its uuid is available for per-contract
logs), validate any supplied `mutationType` against `create|update|delete`,
record execution time, and finalize the log with a success message and a
retention-based expiry. The system SHALL also drive event-driven sync: when an
OpenRegister object changes, it SHALL find all synchronizations whose source is
that register/schema (direct) plus those configured to trigger from related
objects, evaluate per-synchronization trigger conditions
(`sourceConfig.triggerOnlyOnEvents`), resolve parent objects up the relation
graph where required, and run each matching synchronization with `force: true`.


#### Scenario: intern-to-extern push for register/schema source
@e2e exclude a PHP service call (synchronize() dispatching a register/schema source to synchronizeInternToExtern()) with no screen of its own; asserted by PHPUnit

- **GIVEN** a synchronization with `sourceType: register/schema` and an in-memory object
- **WHEN** `synchronize()` is called
- **THEN** a `synchronization_log` of type `internToExtern` is created and `synchronizeInternToExtern()` runs.

#### Scenario: extern-to-intern pull for other source types
@e2e exclude a PHP service call (synchronize() logging an externToIntern run and finalising its expiry) with no screen of its own; asserted by PHPUnit

- **GIVEN** a synchronization with any other `sourceType`
- **WHEN** `synchronize()` is called
- **THEN** a `synchronization_log` of type `externToIntern` is created, `synchronizeExternToIntern()` runs, and the log is finalized with execution time and a success expiry.

#### Scenario: invalid mutation type is rejected
@e2e exclude a PHP service call (synchronize() throwing on a mutationType outside create/update/delete) with no screen of its own; asserted by PHPUnit

- **GIVEN** an invalid `mutationType` (not one of create/update/delete)
- **WHEN** `synchronize()` is called
- **THEN** it throws an `Exception` naming the allowed mutation types.

#### Scenario: object change event drives matching synchronizations
@e2e exclude a background event listener (OpenRegister object events driving handleObjectEventSynchronization() with force) with no screen of its own

- **GIVEN** an OpenRegister object create/update/delete event
- **WHEN** `handleObjectEventSynchronization()` runs
- **THEN** every direct and related-object synchronization that passes `shouldTriggerOnEvent()` is run with `force: true`, and a delete event is forwarded with `mutationType: delete`.

#### Scenario: trigger conditions skip non-matching synchronizations
@e2e exclude a background event listener (shouldTriggerOnEvent() skipping a synchronization whose triggerOnlyOnEvents omits the mutation) with no screen of its own

- **GIVEN** a synchronization configured with `triggerOnlyOnEvents` that does not list the current mutation type
- **WHEN** the event fires
- **THEN** `shouldTriggerOnEvent()` returns false and that synchronization is skipped.

**Notes:**

- `handleObjectEventSynchronization()` catches every `\Exception` per
  synchronization, logs it, and continues to the next — a single failing
  synchronization does not abort the batch. This is observed behavior; callers
  receive no aggregate error signal (silent-continue). Flag for future
  tightening: the method returns `void` so the caller cannot tell which
  synchronizations failed.
- `shouldTriggerOnEvent()` treats an absent/empty `triggerOnlyOnEvents` as
  "always run". The comparison is case-insensitive.
- Methods: `synchronize()`, `synchronizeInternToExtern()`,
  `synchronizeExternToIntern()`, `synchronizeContract()`,
  `handleObjectEventSynchronization()`, `shouldTriggerOnEvent()`,
  `resolveParentObjectForRelatedObjectTrigger()`, `findAllBySourceId()`,
  `getSynchronization()`, `calculateExpires()`.

### Requirement: Source object fetching and pagination (REQ-002)

The system SHALL fetch objects from a synchronization's source according to
`sourceType`. For `api` sources it SHALL resolve the `source` record, enforce the
source's rate-limit watermark before any call, apply Twig-templated endpoints,
and drive pagination via configurable strategies: an optimized parallel mode
(ReactPHP), a sequential fallback, and per-page single fetches, capped by a
safety limit of 50 pages. Next-page resolution SHALL support query-parameter
pagination, body-embedded next endpoints, and OData `$nextLink`. The system SHALL
fetch per-object extra/sub-resource data when configured. `array`,
`register/schema`, and `database` are recognised `sourceType` values for
which `getAllObjectsFromSource()`'s dispatch switch has no matching case;
each falls through with no objects fetched (no-op), identically to any other
unrecognised `sourceType`.

<!-- Previous behavior: this requirement claimed the system "SHALL support
     `array` (static) sources directly" and carried a scenario asserting
     array sources are read without an HTTP call. Neither was ever true —
     `getAllObjectsFromSource()`'s switch has never had a `case 'array':`
     (verified via `git log -S "case 'array':"` returning zero hits across
     all history), and `array` was never a selectable sourceType in the
     synchronization editor UI. This delta corrects the documentation to
     match observed code; it does not change `getAllObjectsFromSource()`'s
     behaviour. -->


#### Scenario: rate-limit watermark cancels the fetch
@e2e exclude an external system (a source rate-limit watermark making checkRateLimit() throw 429 before any call) with no screen of its own; asserted by PHPUnit

- **GIVEN** an `api` source whose `rateLimitRemaining` is `<= 0` and whose `rateLimitReset` is in the future
- **WHEN** fetching begins
- **THEN** `checkRateLimit()` throws a `TooManyRequestsHttpException` (429) carrying `X-RateLimit-*` headers, and the synchronization is cancelled.

#### Scenario: multi-page api source is paginated

- **GIVEN** an `api` source returning multiple pages
- **WHEN** `getAllObjectsFromApi()` runs
- **THEN** pages are followed (parallel when available, sequential otherwise) until no next page is found or the 50-page safety cap is reached.
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceFetchCompletenessTest.php::testNaturalEndOfPaginationIsComplete` and `::testMaxPagesCapMarksIncomplete` (phpunit); getAllObjectsFromApi follows two pages and stops at the first page that finds nothing (3 calls, complete), and a source that always has a next page stops at exactly DEFAULT_MAX_PAGES (50) calls, marked incomplete with max_pages_reached; the parallel path is SynchronizationServiceTest's concurrency cap tests

#### Scenario: OData next link drives pagination
@e2e exclude a PHP service call (getNextlinkFromCall() following an OData $nextLink) with no screen of its own; asserted by PHPUnit

- **GIVEN** a response body containing an OData `$nextLink`
- **WHEN** `getNextlinkFromCall()` / `getNextEndpoint()` evaluate it
- **THEN** the next endpoint is extracted and the loop continues; absence of a next link terminates pagination.

#### Scenario: extra sub-resource data is fetched and merged
@e2e exclude an external system (extraDataConfigs sub-resources fetched and merged by fetchExtraDataForObject()) with no screen of its own; asserted by PHPUnit

- **GIVEN** a synchronization configured with `extraDataConfigs`
- **WHEN** an object is processed
- **THEN** `fetchExtraDataForObject()` / `fetchMultipleExtraData()` fetch the configured sub-resources and merge them per config (dynamic or static endpoint).

#### Scenario: an unrecognised or not-yet-dispatched sourceType yields no fetched objects
@e2e exclude a PHP service call (getAllObjectsFromSource() returning an empty array for an unmatched sourceType) with no screen of its own; asserted by PHPUnit

- **GIVEN** a synchronization with `sourceType` set to `array`, `register/schema`, `database`, or any other value not matched by `getAllObjectsFromSource()`'s dispatch switch
- **WHEN** `getAllObjectsFromSource()` runs
- **THEN** it returns an empty array without making any HTTP call or throwing, and no items reach the per-item processing loop.

**Notes:**

- `getAllObjectsFromSource()` has empty `register/schema` and `database`
  branches marked `@todo: implement`, and no matching case at all for
  `array` — all three silently return an empty array.
- `getAllObjectsFromApi()` carries a `TODO` noting the endpoint-templating
  function is called twice in the flow, pending refactor.
- The 50-page cap (`DEFAULT_MAX_PAGES`) is a hard safety limit against runaway
  pagination loops; it is not configurable per source.
- `getAllObjectsFromArray()` exists and is exercised, but only as a helper
  called from within `getAllObjectsFromApi()`'s response-body parsing (to
  extract an item list via `sourceConfig.resultsPosition`), which is a
  distinct concern from `sourceType` dispatch and is unaffected by this
  delta.
- A synchronization whose source legitimately returns bare scalar items
  (e.g. a JSON array of strings/numbers under `sourceType: api`) is covered
  by the per-item scalar-coercion guard described in this change's
  proposal/design — that guard operates after this requirement's fetch
  stage has already returned the item list, at the per-item boundary shared
  by REQ-003/REQ-008.
- Methods: `getObjectFromSource()`, `getAllObjectsFromSource()`,
  `getAllObjectsFromApi()`, `getAllObjectsFromArray()`, `fetchAllPages()`,
  `fetchAllPagesOptimized()`, `fetchAllPagesSequential()`, `fetchSinglePage()`,
  `fetchSinglePageData()`, `getNextPage()`, `getNextEndpoint()`,
  `getNextPageInfo()`, `getNextlinkFromCall()`, `checkRateLimit()`,
  `getRateLimitHeaders()`, `fetchExtraDataForObject()`, `fetchMultipleExtraData()`.

### Requirement: Mapping, transformation and object identity (REQ-003)

The system SHALL compute a stable identity for each source object: it SHALL
extract an origin id from a configurable `idPosition` (default `id`, dotted-path
lookup) and compute an order-independent hash by recursively sorting the
canonicalised object before hashing. The system SHALL apply the synchronization's
mapping to transform source shape into target shape, and SHALL rewrite
related-object origin ids to their corresponding target ids via reverse contract
lookups (recursively for nested/sub-objects). The system SHALL provide array- and
XML-shape utilities (XML→array, key sanitisation, array-type classification) used
during transformation.


#### Scenario: origin id extracted from configured position
@e2e exclude a PHP service call (getOriginId() dotted-path lookup of idPosition) with no screen of its own; asserted by PHPUnit

- **GIVEN** a source object and a `sourceConfig.idPosition` (or the default `id`)
- **WHEN** `getOriginId()` runs
- **THEN** the value at that dotted path is returned, or an `Exception` is thrown when the position resolves to null.

#### Scenario: order-independent identity hashing
@e2e exclude a PHP service call (hashObject() order-independent identity hashing) with no screen of its own; asserted by PHPUnit

- **GIVEN** two source objects with the same content in different key orders
- **WHEN** `hashObject()` / `sortNestedArray()` compute their hashes
- **THEN** the hashes are equal (order-independent identity).

#### Scenario: related origin ids rewritten to target ids
@e2e exclude a PHP service call (replaceRelatedOriginIds() rewriting origin ids to target ids) with no screen of its own; asserted by PHPUnit

- **GIVEN** a source object containing related-origin ids that already have target contracts
- **WHEN** `replaceRelatedOriginIds()` runs
- **THEN** each origin id is rewritten to its target id via `findTargetIdByOriginId()`, recursively for nested arrays.

#### Scenario: mapping transforms source into target shape

@e2e tests/e2e/spec-coverage/flow-native-sync.spec.ts
- **GIVEN** a synchronization with a configured mapping
- **WHEN** `processMapping()` / `processMappingRule()` run
- **THEN** the source object is transformed into the target shape per the mapping definition.

#### Scenario: XML payload converted to a sanitised array
@e2e exclude a PHP service call (xmlToArray() and encodeArrayKeys() sanitising an XML payload) with no screen of its own; asserted by PHPUnit

- **GIVEN** an XML source payload
- **WHEN** `xmlToArray()` converts it
- **THEN** a nested associative array is produced, and `encodeArrayKeys()` sanitises keys for downstream storage.

**Notes:**

- Identity hashing is the ADR-005 change-detection primitive; the order-stable
  sort exists specifically so semantically-equal objects do not produce spurious
  diffs.
- `replaceIdInString()` performs per-string id substitution and is the
  lowest-level rewrite primitive used by the sub-object cascade.
- Methods: `getOriginId()`, `mapHashObject()`, `hashObject()`,
  `sortNestedArray()`, `replaceRelatedOriginIds()`, `replaceIdInString()`,
  `findTargetIdByOriginId()`, `updateIdsOnSubObjects()`, `updateIdOnSubObject()`,
  `processMapping()`, `processMappingRule()`, `getArrayType()`,
  `isAssociativeArray()`, `xmlToArray()`, `encodeArrayKeys()`,
  `generatePlaceholderValues()`.

### Requirement: Target write, deduplication and file handling (REQ-004)

The system SHALL write each transformed object to its target, branching to an
OpenRegister-specific write when the target is an OR register/schema, and SHALL
maintain one `SynchronizationContract` per object carrying origin/target ids and
hashes for incremental change detection. The system SHALL cascade contract
creation and id rewrites to sub-objects. It SHALL garbage-collect target objects
no longer present in the source (`deleteInvalidObjects()`) unless `force` opts
out, **and unless the run's fetch was incomplete, the run is a test
(`isTest: true`), the computed deletion ratio exceeds the configured
guard threshold without an explicit `forceDeletion` override (REQ-009,
REQ-010, REQ-011), or the Synchronization's `syncMode` is `incremental`
(REQ-018 — this last guard is unconditional and is never bypassed by
`forceDeletion`)**. The system SHALL fetch, persist, and clean up files
referenced by sync objects: download a file via `CallService`, validate the
target object id is a UUID, persist to storage, optionally run async batch
fetching (ReactPHP), and remove orphaned files/attachments no longer
referenced after a sync.

<!-- Previous behavior (as of sync-safety-guardrails): deleteInvalidObjects()
     was gated on fetch-completeness, test-mode, and the deletion-ratio
     guard, but had no awareness of an incremental sync mode — this change
     adds the syncMode === 'incremental' guard as an unconditional
     precondition, on top of (not instead of) the pre-existing guards. -->


#### Scenario: OR target write records a contract

@e2e tests/e2e/spec-coverage/flow-native-sync.spec.ts
- **GIVEN** a transformed object whose target is an OR register/schema
- **WHEN** `updateTarget()` runs
- **THEN** it delegates to `updateTargetOpenRegister()` and a `SynchronizationContract` records the resulting origin/target ids and hashes.

#### Scenario: absent source objects are garbage-collected when the fetch was complete, within the deletion-ratio guard, and syncMode is full
@e2e exclude a PHP service call (deleteInvalidObjects() garbage-collecting absent targets on a complete full-mode fetch) with no screen of its own; asserted by PHPUnit

- **GIVEN** a source no longer returns objects that previously had contracts, a complete fetch (REQ-009), a non-test run, a deletion ratio within the configured threshold (REQ-010), and `syncMode` absent or `full` (REQ-018)
- **WHEN** `deleteInvalidObjects()` runs
- **THEN** the now-absent target objects are deleted (garbage-collected).

#### Scenario: referenced file is fetched and persisted
@e2e exclude a PHP service call (fetchFile() downloading via CallService and validating the object UUID) with no screen of its own; asserted by PHPUnit

- **GIVEN** a sync object referencing a file URL
- **WHEN** `fetchFile()` runs
- **THEN** the file is downloaded via `CallService`, the object id is validated as a UUID before write, and the file is persisted to storage; a null response throws an `Exception`.

#### Scenario: batch file fetch with cleanup
@e2e exclude a PHP service call (concurrent batch file fetching and cleanupOrphanedFiles()) with no screen of its own; asserted by PHPUnit

- **GIVEN** a batch of file references
- **WHEN** `startAsyncFileFetching()` / `executeAsyncFileFetching()` / `processMultipleFilesWithCleanup()` run
- **THEN** files are fetched concurrently and orphaned files are cleaned up afterward via `cleanupOrphanedFiles()`.

#### Scenario: unreferenced attachments are removed
@e2e exclude a PHP service call (cleanupFilesFromAttachments() removing stale attachments) with no screen of its own; asserted by PHPUnit

- **GIVEN** a previously-synced object whose attachments are no longer referenced
- **WHEN** `cleanupFilesFromAttachments()` runs
- **THEN** the stale attachments are removed from the object.

**Notes:**

- `fetchFile()` builds the request endpoint from source-supplied
  `location`/`sourceConfiguration` and substitutes `{{ originId }}` into a
  JSON-encoded config. The endpoint is attacker-influenceable via source
  configuration; combined with `base64_decode` of the response body this is a
  surface worth a dedicated SSRF/content-handling review (flagged, not changed).
- `fetchFileSafely()` wraps `fetchFile()` and swallows exceptions so an async
  batch continues past individual file failures — a silent-fail path; failed
  fetches are not surfaced to the caller as a structured error.
- `updateTargetOpenRegister()` is the only fully-wired target-write branch;
  non-OR targets are handled generically by `writeObjectToTarget()`.
- **See REQ-009/REQ-010/REQ-011/REQ-012/REQ-013 (sync-safety-guardrails) for
  the deletion-gating, test-run no-write, ad-hoc Source, and duplicate-contract
  detection behaviour layered onto this requirement, and REQ-016/REQ-017/
  REQ-018/REQ-019 (cdc-incremental-sync) for the incremental-mode fetch
  filtering, watermark, and unconditional deletion-block layered on top of
  those.**
- Methods: `updateTarget()`, `updateTargetOpenRegister()`,
  `writeObjectToTarget()`, `deleteInvalidObjects()`, `processSyncContract()`,
  `updateContractsForSubObjects()`, `processSynchronizationObject()`,
  `writeFile()`, `fetchFile()`, `fetchFileSafely()`, `startAsyncFileFetching()`,
  `executeAsyncFileFetching()`, `processMultipleFilesWithCleanup()`,
  `cleanupOrphanedFiles()`, `cleanupFilesFromAttachments()`,
  `shouldPublishFile()`, `getFileContext()`, `getFilenameFromHeaders()`,
  `synchronizeToTarget()`, `detectDuplicateContracts()`.

### Requirement: Sync rule pipeline and management/integration surface (REQ-005)

The system SHALL run a configurable, ordered rule pipeline at defined timings
during a sync (mirroring `EndpointService::processRules`): rules are loaded,
sorted by `order`, condition-checked, and dispatched by type
(`error`, `mapping`, `synchronization`, `save_object`, `fetch_file`,
`write_file`, `extend_input`); an `error` rule short-circuits the pipeline with a
500 `JSONResponse`, and an unsupported rule type throws. The system SHALL expose a
REST surface to manage and observe synchronizations (page/contracts/logs/test/
run/statistics/logsExport/deleteLog) and contracts (activate/deactivate/execute/
statistics/performance/export), and SHALL register an ADR-019
`IIntegrationProvider` (`SynchronizationContractProvider`) that lists sync
contracts for an object and reports id/label/icon/group/required-app/storage-
strategy/health/enablement.


#### Scenario: ordered rule pipeline transforms running data

- **GIVEN** a synchronization with configured `actions` (rules)
- **WHEN** `processRules()` runs for a given timing
- **THEN** rules whose timing matches and whose conditions pass are applied in `order`, each transforming the running data.
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceRulePipelineTest.php::testRulesRunInOrderAndOnlyWhenTimingAndConditionsMatch` (phpunit); backend behaviour with no browser surface

#### Scenario: error rule short-circuits the pipeline

- **GIVEN** a rule of type `error` whose conditions pass
- **WHEN** the pipeline reaches it
- **THEN** `processErrorRule()` returns a `JSONResponse` and the pipeline returns that error immediately.
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceRulePipelineTest.php::testAnErrorRuleShortCircuitsWithItsResponse` (phpunit); backend behaviour with no browser surface

#### Scenario: run endpoint executes a synchronization by id

- **GIVEN** an authenticated user calls `POST .../synchronizations/{id}/run`
- **WHEN** the controller resolves the synchronization by id
- **THEN** `synchronize()` runs and the log/contract result is returned; a missing id returns 404 and a sync error returns 400 (with rate-limit headers when present).
- @e2e exclude covered by `tests/Unit/Controller/SynchronizationsControllerActionsTest.php::testRunPassesTheRequestFlagsToTheEngine` (phpunit); run(sync-1) resolves the synchronization, calls synchronize() with the request's flags and answers 200 with its result; in the same file testRunRefusesWithoutAUserAndAnswers404ForAnUnknownSynchronization pins the 404, testAFailedRunWithoutARunRecordOmitsTheRunId the 400 and testAFailedRunPassesTheExceptionHeadersOn the rate-limit headers

#### Scenario: ADR-019 provider lists contracts with metadata

- **GIVEN** a request to the ADR-019 provider's `list()` for an object id
- **WHEN** it runs
- **THEN** the synchronization contracts for that object are returned, alongside provider metadata from `getId/getLabel/getIcon/getGroup/getRequiredApp/getStorageStrategy/health/isEnabled`.
- @e2e exclude covered by `tests/Unit/Service/Integration/SynchronizationContractProviderContractTest.php::testTheQueryFiltersOnTheTargetIdOnly` (phpunit); list() for object-7 queries synchronization_contract filtered on targetId object-7 only and answers its contract row with the synchronization link; testTheLeafDeclaresItsMetadataAndAddsNoPermissionOfItsOwn pins getId, getLabel, getIcon, getGroup, getRequiredApp, getStorageStrategy and isEnabled

#### Scenario: unsupported rule type fails as a 500

- **GIVEN** a rule type not in the supported set
- **WHEN** `processRules()` dispatches it
- **THEN** an `Exception` is thrown, caught, logged, and returned as a 500 `JSONResponse` (`Rule processing failed`).

**Notes:**

- **SECURITY (IDOR / OWASP A01:2021):** every method on
  `SynchronizationsController` and `SynchronizationContractsController` carries
  `@NoAdminRequired` + `@NoCSRFRequired` and resolves its target by an arbitrary
  caller-supplied id with no per-object ownership/admin guard in the body
  (verified on `run()`: it calls `orObjectService->find(id: $id, ...)` and
  immediately executes `synchronize()`). Any authenticated Nextcloud user can
  trigger arbitrary sync runs, dry-runs, contract execution/activation, log
  export, and log deletion against any synchronization id. This is observed
  behavior, flagged here per the integriq security-finding history (IDOR /
  silent-swallow / XXE class); it is NOT fixed in this retrofit. Recommend a
  follow-up authorization change (ADR-005 / ADR-023 action-level authz).
- `processRules()` catches every `Exception` and returns a 500 `JSONResponse`
  describing the failure; the message includes `$e->getMessage()`, which may leak
  internal detail to the caller — flag for review.
- Statistics helpers (`statistics()`, `logsStatistics()`, `performance()`,
  `calculateMedian()`, `getSlowestStage()`, `calculateEfficiencyRatio()`)
  aggregate timing/log data and are read-only.
- Methods: `processRules()`, `getRuleById()`, `checkRuleConditions()`,
  `processSaveObjectRule()`, `processExtendInputRule()`, `processSyncRule()`,
  `processFetchFileRule()`, `processWriteFileRule()`, `processErrorRule()`,
  `page()`, `contracts()`, `logs()`, `test()`, `run()`, `statistics()`,
  `logsStatistics()`, `logsExport()`, `deleteLog()`, `activate()`,
  `deactivate()`, `execute()`, `performance()`, `export()`,
  `calculateMedian()`, `getSlowestStage()`, `calculateEfficiencyRatio()`,
  `list()`, `getId()`, `getLabel()`, `getIcon()`, `getGroup()`,
  `getRequiredApp()`, `getStorageStrategy()`, `health()`, `isEnabled()`.
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceRulePipelineTest.php::testAnUnsupportedRuleTypeBecomesA500` (phpunit); backend behaviour with no browser surface

### Requirement: `nextcloud-table` source/target dispatch (REQ-014)

`SynchronizationService::getAllObjectsFromSource()` MUST dispatch
`sourceType: nextcloud-table` to the Tables source adapter (see
`tables-bridge` REQ-002) instead of falling through with no matching `case`.
`SynchronizationService::updateTarget()` MUST dispatch `targetType:
nextcloud-table` to the Tables target adapter (see `tables-bridge` REQ-001)
instead of throwing `Unsupported target type`. `SynchronizationService::
deleteInvalidObjects()` MUST dispatch `targetType: nextcloud-table` through
the same guarded deletion path described in `tables-bridge` REQ-005 — this
requirement does not itself define the deletion-safety guard (that is
`sync-safety-guardrails`'s concern); it only establishes that
`nextcloud-table` is a recognised branch of that shared dispatch, not a
type that silently no-ops or bypasses the guard.


#### Scenario: source fetch dispatches to the Tables adapter

- **GIVEN** a synchronization with `sourceType: nextcloud-table`
- **WHEN** `getAllObjectsFromSource()` runs
- **THEN** the Tables source adapter is invoked and its returned rows are
  used as the fetched objects, exactly as the `api` branch returns
  `getAllObjectsFromApi()`'s result
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceTest.php::testGetAllObjectsFromSourceDispatchesNextcloudTable` (phpunit); a nextcloud-table source calls the Tables adapter's fetchAllRows once and returns its rows unchanged

#### Scenario: target write dispatches to the Tables adapter instead of throwing

- **GIVEN** a synchronization with `targetType: nextcloud-table`
- **WHEN** `updateTarget()` runs
- **THEN** the Tables target adapter is invoked
- **AND** no `Unsupported target type` exception is thrown (unlike an
  unrecognised type, which still throws per the base spec's REQ-001
  `default` branch)
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceTest.php::testUpdateTargetNextcloudTableCreatesRowAndSetsTargetId` (phpunit); a nextcloud-table target calls the adapter's writeRow and records the row id, and testUpdateTargetUnrecognisedTypeStillThrows keeps the default branch throwing

#### Scenario: an unrecognised type (not nextcloud-table) still throws

- **GIVEN** a synchronization with `targetType: some-future-type` that is
  neither `register/schema`, `api`, `database`, nor `nextcloud-table`
- **WHEN** `updateTarget()` runs
- **THEN** it still throws `Unsupported target type: some-future-type`,
  unchanged from the base spec's existing `default` branch behavior
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceTest.php::testUpdateTargetUnrecognisedTypeStillThrows` (phpunit); backend behaviour with no browser surface

### Requirement: Per-item isolation and dead-letter capture during extern-to-intern sync (REQ-008)

The system MUST wrap each per-object call to `processSynchronizationObject()`
inside `SynchronizationService::synchronizeExternToIntern()`'s object loop
(the `foreach ($objectList as $object)`) in a `try/catch (\Throwable)`. On a
caught exception, the system MUST persist a `sync_item_dead_letter` object
capturing: the synchronization's uuid, the best-effort `originId` (when
resolvable before the failure), the raw source `$object` as `payload`, the
exception message as `error`, `phase: 'item-processing'`, and
`status: 'failed'`; increment `result['objects']['invalid']`; and continue
processing the remaining objects in `$objectList`. A single item's failure
MUST NOT abort processing of the remaining objects in the same sync pass,
and MUST NOT prevent `synchronize()` from completing and persisting its
`synchronization_log` with a summary reflecting the partial success
(previously: an uncaught exception from `processSynchronizationObject()`
propagated through the un-guarded loop and aborted the entire pass for
every remaining object — verified absent in HEAD prior to this change).

Dead-lettered items are captured for **manual** replay only — the system
MUST NOT schedule an automatic retry sweep for `sync_item_dead_letter`
entries (unlike event delivery's `EventRetryJob`), since item transformation
and write failures are typically deterministic (mapping/config/data errors)
rather than transient.


#### Scenario: one bad item does not abort the sync pass

- **GIVEN** a synchronization fetching 10 objects from its source, where
  object #4's mapping throws an exception
- **WHEN** `synchronize()` runs
- **THEN** objects #1-3 and #5-10 SHALL be processed normally (contracts
  created/updated as applicable)
- **AND** object #4 SHALL be captured as a `sync_item_dead_letter` entry with
  `status = 'failed'`
- **AND** `result['objects']['invalid']` SHALL be incremented by 1
- **AND** the `synchronization_log` SHALL be persisted reflecting 9
  successfully-processed objects and 1 invalid
- @e2e exclude covered by `tests/Unit/Service/SynchronizationItemIsolationTest.php::testOneBadItemDoesNotAbortTheSyncPass` (phpunit); backend behaviour with no browser surface

#### Scenario: dead-lettered items are not automatically retried
@e2e exclude a background job rule (no automatic retry of sync_item_dead_letter entries on the next scheduled run) with no screen of its own

- **GIVEN** a `sync_item_dead_letter` entry with `status = 'failed'`
- **WHEN** the next scheduled run of the same synchronization occurs
- **THEN** no automatic re-attempt of the dead-lettered item SHALL occur
  outside of an explicit operator replay action (REQ-DLR-007/008 in
  `dead-letter-replay`)

#### Scenario: a repeat failure updates the open dead letter
@e2e exclude backend dead-letter bookkeeping with no screen of its own; covered by `tests/Unit/Service/SyncItemDeadLetterServiceTest.php::testRepeatFailureUpdatesTheOpenEntry` (phpunit)

- **GIVEN** an open (`status = 'failed'`) `sync_item_dead_letter` for synchronization S, origin id O, phase `item-processing`
- **WHEN** the next run of S fails on O again
- **THEN** that entry SHALL get the new error and payload, `retryCount` SHALL go up by one and an attempt SHALL be appended (the newest 50 are kept), and no new entry SHALL be created
- **AND** when there is no open entry for (S, O), or the failure has no origin id, a new entry SHALL be created

#### Notes

- `phase` is fixed to the literal `'item-processing'` in this change —
  `processSynchronizationObject()` has no internal phase boundaries exposed
  to a caller today, and distinguishing `fetch`/`mapping`/`write` precisely
  would require refactoring internals of `SynchronizationService`
  (~6,700 lines). The field is a free-form string (not a locked enum) so a
  follow-up change can populate it more precisely without a schema
  migration. Observed limitation; flagged in design.md Open Questions.
- Fetch-stage failures (`TooManyRequestsHttpException` from
  `getAllObjectsFromSource()`) are already isolated one level higher (caught
  in `synchronizeExternToIntern()` before the object loop, per the existing
  REQ-002 rate-limit scenario) and are NOT captured as
  `sync_item_dead_letter` entries — they short-circuit the whole pass with
  `rateLimitException`, which is a distinct pre-existing behavior this
  change does not alter.

### Requirement: Fetch-completeness tracking during source pagination (REQ-009)

The system SHALL track, for every extern→intern fetch of an `api` source,
whether the fetch completed (every page was retrieved successfully and
pagination ended because the source reported no further page) or was
incomplete (any page returned a non-2xx/unclassifiable response, any page
fetch failed outright, or the `DEFAULT_MAX_PAGES` safety cap was reached
while a further page was still available). This signal SHALL be available to
the caller of `getAllObjectsFromSource()` / `getAllObjectsFromApi()` without
changing either method's existing return type (an array of fetched objects).
A `429` rate-limit response SHALL continue to be surfaced as a thrown
`TooManyRequestsHttpException` (unchanged) and SHALL also be treated as an
incomplete fetch by the caller catching it.


#### Scenario: a non-2xx page response marks the fetch incomplete

- GIVEN an `api` source synchronization with 3 pages of data
- WHEN page 2 of 3 returns HTTP 500
- THEN the fetch stops at page 2 and is marked incomplete with a
  `failureReason` identifying the failed page
- AND the objects successfully retrieved from page 1 are still returned to
  the caller (so the fetch failure is visible without discarding partial
  results)
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceFetchCompletenessTest.php::testPartialPaginationMarksIncompleteAndBlocksDeletion` (phpunit); backend behaviour with no browser surface

#### Scenario: a refused page closes the run as failed, not as a success that found nothing

- GIVEN an `api` source synchronization whose first page answers `400` (for example WooCommerce `rest_invalid_param`)
- WHEN the run closes
- THEN the run log message is `Source fetch failed: the source answered HTTP 400. Nothing was read.`, never `Success`
- AND the run log result carries `fetch` with `complete: false`, `failureReason: page_fetch_failed` and the `status` the source gave
- AND the run's progress record finishes with status `failed`, so the run list offers Run again
- AND when pages were read before the refused one, the message names how many and says nothing was deleted
- AND a fetch stopped by the page cap, or a complete fetch, still closes as `Success`
- @e2e exclude covered by `tests/Unit/Service/SynchronizationRefusedFetchTest.php::testARefusedFirstPageFailsTheRun` (phpunit); backend behaviour with no browser surface

#### Scenario: a natural end of pagination is marked complete
@e2e exclude an external system (an api source ending pagination on an empty HTTP 200 page marking the fetch complete) with no screen of its own; asserted by PHPUnit

- GIVEN an `api` source synchronization whose last page returns zero objects
  with HTTP 200
- WHEN pagination runs to completion
- THEN the fetch is marked complete
- AND this is indistinguishable in outcome from today's pre-existing correct
  behaviour for a genuinely-empty final page

#### Scenario: reaching the pagination safety cap marks the fetch incomplete
@e2e exclude an external system (a source paging past the 50-page DEFAULT_MAX_PAGES cap, failureReason max_pages_reached) with no screen of its own; asserted by PHPUnit

- GIVEN an `api` source synchronization whose source keeps returning
  non-empty pages past the `DEFAULT_MAX_PAGES` (50) safety limit
- WHEN the safety cap is reached
- THEN the fetch stops (unchanged — the cap remains a hard limit) and is
  marked incomplete with `failureReason: max_pages_reached`

#### Scenario: static and no-op source types are always complete
@e2e exclude a pure data rule (array, register/schema and database source types always reporting a complete fetch) with no screen of its own; asserted by PHPUnit

- GIVEN a synchronization with `sourceType: array` (static source) or
  `sourceType: register/schema`/`database` (currently no-op)
- WHEN a fetch runs
- THEN the fetch is marked complete (nothing can partially fail on these
  paths today)

### Requirement: Deletion is gated on fetch-completeness and a configurable deletion-ratio guard (REQ-010)

The system SHALL NOT run `deleteInvalidObjects()`'s garbage-collection pass
when the preceding fetch for that run was incomplete (REQ-009). When the
fetch was complete, the system SHALL compare the number of contracts that
would be deleted (contracts whose target id was not seen in the current run)
against the total number of existing contracts for that synchronization; when
this ratio exceeds a configurable per-synchronization threshold
(`sourceConfig.deletionRatioThreshold`, default `0.10`), the system SHALL
abort the deletion pass, log a warning-level message, and dispatch a
`SynchronizationDeletionGuardedEvent`, unless the caller supplied an explicit
`forceDeletion` override. This ratio guard SHALL NOT apply to the
`deleteRestriction` (single-object, event-driven) deletion path, which is
already scoped to an explicitly-identified object. The `forceDeletion`
override SHALL be a distinct parameter from the pre-existing `force`
parameter (which bypasses unchanged-hash skipping and is already applied
automatically by event-driven re-syncs) so that automatic re-syncs can never
silently bypass this guard.


#### Scenario: incomplete fetch blocks deletion entirely

- GIVEN a synchronization with 100 existing contracts
- WHEN a run's fetch is marked incomplete (REQ-009) for any reason
- THEN `deleteInvalidObjects()` is not invoked for that run
- AND 0 objects are deleted
- AND the run's log records the deletion was skipped due to an incomplete
  fetch
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceFetchCompletenessTest.php::testAnIncompleteFetchAgainstAHundredContractsDeletesNothingAndLogsWhy` (phpunit); a fetch that fails on page 2 is incomplete, the deletion pass is refused before it counts candidates (no target write), 0 of 100 contracts are deleted and the skip is logged with its reason

#### Scenario: a 429 rate-limit response blocks deletion

- GIVEN a synchronization with existing contracts
- WHEN the source returns HTTP 429 on the first page of a run
- THEN the run's fetch result is empty AND is treated as incomplete
- AND `deleteInvalidObjects()` is not invoked
- AND the caller still receives the `TooManyRequestsHttpException` (429,
  with rate-limit headers) as before — only the deletion side-effect changes
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceFetchCompletenessTest.php::testRateLimit429BlocksDeletionAndStillThrows` (phpunit); backend behaviour with no browser surface

#### Scenario: deleting more than the default threshold aborts and is logged

- GIVEN a synchronization with 100 existing contracts and a complete fetch
  that would delete 15 of them (15%, above the 10% default)
- WHEN `deleteInvalidObjects()` runs
- THEN no objects are deleted
- AND a warning-level log entry and a `SynchronizationDeletionGuardedEvent`
  are recorded with the computed ratio and threshold
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceDeletionRatioGuardTest.php::testDefaultThresholdAbortsLogsAndDispatches` (phpunit); backend behaviour with no browser surface

#### Scenario: an explicit `forceDeletion` override proceeds past the ratio guard

- GIVEN the same 100-contract/15%-deletion scenario above
- WHEN the run is invoked with `forceDeletion: true`
- THEN the 15 objects are deleted as they would have been before this change
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceDeletionRatioGuardTest.php::testForceDeletionOverridesRatioGuard` (phpunit); backend behaviour with no browser surface

#### Scenario: a per-synchronization threshold override changes the guard point
@e2e exclude no screen exists yet for the per-synchronization sourceConfig.deletionRatioThreshold setting; asserted by PHPUnit

- GIVEN a synchronization with `sourceConfig.deletionRatioThreshold` set to
  `0.5`
- WHEN a complete fetch would delete 30% of existing contracts
- THEN the deletion proceeds without requiring `forceDeletion` (30% < 50%)

#### Scenario: the deleteRestriction single-object delete path is not ratio-guarded
@e2e exclude a background event (an ObjectDeletedEvent single-object delete bypassing the deletion-ratio guard) with no screen of its own

- GIVEN an OpenRegister `ObjectDeletedEvent` triggers a synchronization run
  with `mutationType: delete` and `sourceConfig.restrictDeletion: true`
- WHEN `deleteInvalidObjects()` runs with that single object's origin id in
  `$data`
- THEN the single matching object is deleted regardless of what percentage
  of the synchronization's total contracts it represents

### Requirement: Test runs make no writes (REQ-011)

A synchronization run invoked with `isTest: true` SHALL NOT create, update,
or delete any `SynchronizationContract`, any target object, or any `Source`
object, and SHALL NOT persist any change to the `Synchronization` entity
itself (including its `targetLastSynced` timestamp).


#### Scenario: a test run against a synchronization with existing synced objects deletes nothing

- GIVEN a synchronization with 50 previously-synced objects and contracts
- WHEN `POST .../synchronizations/{id}/test` is called
- THEN 0 objects are deleted
- AND all 50 pre-existing target objects and contracts remain unchanged
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceTestRunNoWriteTest.php::testTestRunDeletesNothing` (phpunit); backend behaviour with no browser surface

#### Scenario: a test run does not persist the synchronization's own state
@e2e exclude no screen exists yet for a synchronization's targetLastSynced timestamp; asserted by PHPUnit

- GIVEN a synchronization with `targetLastSynced` set to a prior timestamp
- WHEN a test run completes
- THEN the synchronization's persisted `targetLastSynced` is unchanged
- AND the returned log/result reflects what the test observed without
  mutating stored state

#### Scenario: a test run against a changed object does not write the target
@e2e exclude a storage rule (a test run returning the transformed object without writing the target or its contract) with no screen of its own; asserted by PHPUnit

- GIVEN a source object whose content differs from its existing contract's
  `originHash`
- WHEN a test run processes that object
- THEN the transformed result is returned to the caller for inspection
- AND no target object is created or updated
- AND no contract is created or updated

#### Scenario: a test run stores no contract log
@e2e exclude no screen exists yet for synchronization_contract_log rows; asserted by PHPUnit

- GIVEN a synchronization whose source object has an existing contract
- WHEN a test run processes that object
- THEN no `synchronization_contract_log` row is created or updated
- AND the contract log the run built (closed with `targetResult: test`) is
  returned to the caller in the result instead (#1008)

#### Scenario: a test run tolerates the uuid-less contracts it necessarily produces

- GIVEN a synchronization whose source objects have no previously-persisted
  contract
- WHEN a test run processes them
- THEN the run completes and reports its result
- AND no lookup is attempted for the contract references it never assigned —
  persisting the contract is what would have assigned a uuid, and this
  requirement forbids that
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceTestRunContractEmbedTest.php::testTestRunWithUnpersistedContractDoesNotThrow` and `tests/Unit/Service/SynchronizationServiceTestRunContractEmbedTest.php::testUnresolvableContractsEmbedAsNull` (phpunit); a lookup of a never-assigned reference is typed string|int and would throw, so the completed run proves none was attempted

#### Scenario: reference lists report references, not one slot per object
@e2e exclude a pure data rule (run-log contracts, logs and _embed.contracts compacted in lockstep) with no screen of its own; asserted by SynchronizationServiceTestRunContractEmbedTest

- WHEN a run finalises its log
- THEN `result.contracts`, `result.logs` and `result._embed.contracts` contain
  only entries that reference something, with `_embed.contracts` compacted in
  lockstep with `contracts` so the two stay aligned by position
- AND the returned payload is identical to the persisted row, both being taken
  from the same normalised log
- AND the object tallies still report every processed object

Notes: both scenarios are regression guards, covered by
`SynchronizationServiceTestRunContractEmbedTest`.

`POST .../{id}/test` answered 500 (`findContract(): Argument #1 ($id) must be
of type string|int, null given`) for every first-ever dry run, because the
embedding step mapped the null ids this requirement guarantees through a
lookup typed to reject them.

Separately, the engine appends to `contracts`/`logs` once per processed object
whether or not there is a reference, so a 100-object dry run reported three
hundred nulls. `SynchronizationLogService` had a normaliser for exactly this
but applied it only to the copy headed for storage, so the API response and
the stored row disagreed — the response carried the nulls, the row did not. It
now normalises the log itself, which is what both are serialised from.

### Requirement: Ad-hoc Source resolution does not persist a new Source (REQ-012)

The system SHALL use a transient, in-memory source configuration, and SHALL
NOT persist a new `Source` object, when a synchronization run is invoked with
an ad-hoc `source` location string that does not match any existing,
admin-configured Source's `location`. Resolution against an already-configured
Source (matching `location`) is unaffected and continues to reuse that
persisted Source, including its rate-limit watermark state.


#### Scenario: an ad-hoc location with no matching Source does not create one
@e2e exclude a storage rule (a run on an unmatched ad-hoc source location persisting no new Source) with no screen of its own; asserted by PHPUnit

- GIVEN no existing Source has `location` equal to
  `https://example.test/ad-hoc-feed`
- WHEN a synchronization run is invoked with
  `source: "https://example.test/ad-hoc-feed"`
- THEN the run fetches from that location successfully
- AND no new `Source` object is persisted in OpenRegister as a result

#### Scenario: an ad-hoc location that matches an existing Source reuses it unchanged
@e2e exclude a storage rule (a run on an ad-hoc location reusing the matching Source and its rate-limit watermark) with no screen of its own; asserted by PHPUnit

- GIVEN an existing, admin-configured Source with
  `location: "https://example.test/configured-feed"` and rate-limit state
- WHEN a synchronization run is invoked with
  `source: "https://example.test/configured-feed"`
- THEN that existing Source is reused, including its rate-limit watermark
- AND no new Source object is created

### Requirement: Duplicate synchronization contracts are surfaced, never silently removed (REQ-013)

The system SHALL log a warning identifying all duplicate contract ids, and
SHALL NOT automatically delete or merge any of them, when processing a
source object finds more than one `SynchronizationContract` for the same
`(synchronizationId, originId)` pair.


#### Scenario: a pre-existing duplicate contract pair is logged, not deleted
@e2e exclude a storage rule (duplicate contracts for one originId logged as a warning, never deleted) with no screen of its own; asserted by PHPUnit

- GIVEN two `SynchronizationContract` objects exist for the same
  synchronization and the same `originId` (e.g. from data created before
  this change, or a race between two concurrent runs)
- WHEN a run processes a source object with that `originId`
- THEN a warning is logged identifying both contract ids
- AND neither contract nor its target object is deleted by this detection

#### Scenario: the common case of exactly one contract per originId is unaffected
@e2e exclude a storage rule (no duplicate-contract warning when each originId has exactly one contract) with no screen of its own; asserted by PHPUnit

- GIVEN a synchronization where every `originId` has exactly one contract
- WHEN a run processes those objects
- THEN no duplicate-contract warning is logged
- AND behaviour is identical to before this change

### Requirement: The contract is persisted before the after-rules run (REQ-021)

A synchronization SHALL NEVER write a target object for a source object that
already has one. To make that structural rather than reportable:

1. **Contract first.** Before a new source object is mapped or written, the system
   SHALL claim its `SynchronizationContract` under a uuid derived from
   `(synchronizationId, originId)`, with an insert that fails when that uuid
   already exists (OpenRegister's `failIfExists` save policy). A run that
   loses the claim SHALL NOT write the object.
2. **Target uuid known before the write.** The target uuid is random, but it
   SHALL be chosen when the contract is claimed and saved with it (marked
   `targetLastAction: claimed`), before the object is written. A contract without
   a target uuid (its target was deleted and the source record came back) SHALL
   be saved with a new random uuid before the write. A contract update lost after
   the write therefore leads to an update of the same object, never a second one.
3. **Persist right after the write.** The contract SHALL be persisted with its
   `targetId` immediately after the target write, BEFORE the `after`-timed rules
   (which fetch files) run, and updated in place (matched on its `uuid`) with the
   rule outcomes afterwards.
4. **No buffered writes.** A target write SHALL NOT be deferred to a later batch
   flush; a contract MAY NOT be recorded while its target write is pending.

A contract records ONLY that source object X maps to target object A, so that a
re-run writes X's changes to A instead of creating a second A. It is NOT a record
that everything downstream of the target write succeeded.

This tightens REQ-013, which only requires duplicates to be *detected* after the
fact. Persisting the mapping first makes the duplicate class structurally
impossible rather than merely reportable.


#### Scenario: a failure in the after-rules does not lose the mapping

- GIVEN a synchronization whose `after` rules fetch a file for each object
- AND the file fetch throws for a given source object (a missing filename, an
  unresolvable object id, an upstream 404 or timeout, or a failed save)
- WHEN the run processes that object
- THEN the target object has been written
- AND its contract exists, carrying the `originId` -> `targetId` mapping
- AND the item is reported as `invalid` with the reason logged
- AND a subsequent run matches that contract and UPDATES the same target object
- AND no second target object is created for that `originId`
- @e2e exclude covered by `tests/Unit/Service/SynchronizationContractFirstTest.php::testAFailingAfterRuleKeepsTheWrittenTargetAndItsContract` and `tests/Unit/Service/SynchronizationContractFirstTest.php::testAfterAFailingAfterRuleTheNextRunUpdatesTheSameTarget` (phpunit); a throwing after rule leaves the target written and its contract kept, the item counts invalid with the reason logged, and the next run updates the same target with no second contract

#### Scenario: the happy path still writes exactly one contract row

- GIVEN a synchronization whose `after` rules complete without error
- WHEN a run creates a new target object
- THEN the contract is claimed once before the write and updated after it
- AND exactly one contract row exists for that `(synchronizationId, originId)`
- @e2e exclude covered by `tests/Unit/Service/SynchronizationContractFirstTest.php::testTheHappyPathClaimsOnceAndUpdatesTheSameRowAfterTheWrite` (phpunit); one new object through synchronize(): one claim save, the claim carries no originHash when the write starts, a later save updates the same derived-uuid row with originHash and the written targetId, and exactly one contract row exists for (synchronizationId, originId)

#### Scenario: an unchanged object still skips without writing a contract

- GIVEN a source object whose hash matches its existing contract
- WHEN a run processes it
- THEN the run returns `skip` before the target write
- AND no contract write occurs
- @e2e exclude covered by `tests/Unit/Service/SynchronizationContractFirstTest.php::testAnUnchangedObjectSkipsWithoutWritingAContract` (phpunit); a second synchronize() of the same source object writes no target and saves no contract (save count and stored contract unchanged after the first run)

#### Scenario: a contract that cannot be saved fails the item, not the run

- GIVEN the target write succeeds but saving its contract throws
- WHEN the run processes that object
- THEN the item is reported as `invalid` with a reason naming the target object
- AND the run continues with the next object
- AND the deletion pass of that run does not delete the written object
- AND the next run updates that same object, because the claimed contract names it
- @e2e exclude covered by `tests/Unit/Service/SynchronizationContractFirstTest.php::testAContractThatCannotBeSavedFailsTheItemWithItsReason` (phpunit); backend behaviour with no browser surface

#### Scenario: a concurrently claimed object is skipped

- GIVEN another run claimed the contract for an `originId` less than an hour ago
  and has not yet recorded its result
- WHEN this run processes that object
- THEN it does not write the object and reports a conflict
- AND the deletion pass keeps the target that run's contract names
- AND a claim older than an hour is taken over
- @e2e exclude covered by `tests/Unit/Service/SynchronizationContractFirstTest.php::testAnObjectAnotherRunIsWritingIsSkipped` and `tests/Unit/Service/SynchronizationContractFirstTest.php::testAStaleUnfinishedClaimIsTakenOver` (phpunit); backend behaviour with no browser surface

### Requirement: Batch-level approval gate before target writes (REQ-015)

The orchestrator (REQ-001) MUST, when a Synchronization's
`sourceConfig.requiresApproval` is `true`, after source fetch and mapping
complete and before the `updateTarget()` write loop (REQ-004) begins, check for an
existing `approved` `approval_request` whose `synchronizationId` matches
this synchronization and whose approval has not yet been consumed by a
write. If none exists, the system MUST create exactly one `approval_request`
for the run (with `synchronizationId` set instead of `endpointId`/`ruleId`,
per `approval-workflow`'s schema), notify the configured `approverGroup`
(`approval-workflow` REQ-002), finalize the `synchronization_log` with a
`pending_approval` outcome, and return without writing any target object.
If an approved, unconsumed `approval_request` exists for this
synchronization, the write loop MUST proceed normally and the
`approval_request` MUST be marked consumed on completion.


#### Scenario: a gated synchronization pauses before any writes

- **GIVEN** a Synchronization with `sourceConfig.requiresApproval: true` and
  no existing `approval_request` for it
- **WHEN** `synchronize()` runs and source fetch + mapping complete
- **THEN** an `approval_request` is created with this synchronization's id,
  the approver group is notified, the `synchronization_log` records a
  `pending_approval` outcome, and no target objects are written or
  garbage-collected
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceApprovalGateTest.php::testGatedSyncPausesBeforeWrites` (phpunit); backend behaviour with no browser surface

#### Scenario: approval resumes the batch write via a bypass token, not a re-serialized payload

- **GIVEN** an `approval_request` for a gated synchronization is approved
- **WHEN** `ApprovalService::resume()` re-invokes `synchronize()` with
  `force: true` and the approved request's id
- **THEN** the gate check finds the approved, unconsumed `approval_request`,
  the `updateTarget()` write loop proceeds for every fetched/mapped object,
  and the `approval_request` is marked consumed on completion
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceApprovalGateTest.php::testAnAcceptOfAnUnchangedSourceWrites` (phpunit); synchronize(force: true, approvalRequestId) finds the approved request, writes every previewed object through updateTarget() and marks the request consumed

#### Scenario: an ungated synchronization is unaffected
@e2e exclude a PHP service call (synchronize() on an ungated synchronization creating no approval_request) with no screen of its own; asserted by PHPUnit

- **GIVEN** a Synchronization with `sourceConfig.requiresApproval` absent or
  `false`
- **WHEN** `synchronize()` runs
- **THEN** the write loop proceeds exactly as before this change, with no
  `approval_request` created

#### Notes

- The gate is evaluated once per synchronization run, not per object —
  garbage collection (`deleteInvalidObjects()`) and per-object contract
  writes are both part of the gated write phase and do not run until
  approval.
- Rejecting or letting a gated synchronization's `approval_request` expire
  applies the same `onReject`/`onTimeout` outcomes as the endpoint-rule
  case (`approval-workflow` REQ-004/REQ-005); a `skip` outcome for a
  synchronization means the run completes with zero writes rather than
  skipping a single rule.

### Requirement: Bulk gzip/JSONL source ingestion (REQ-006)

`SynchronizationService::fetchSinglePageData()` MUST detect a
gzip-compressed response body via, in order: an explicit
`Source.configuration.decompress === "gzip"` hint; the fetched endpoint
ending in `.gz` (checked against the endpoint path or any query-string
value, to cover `/download?name=full.jsonl.gz`-shaped registry endpoints);
or an `application/gzip` response Content-Type header (case-insensitive
substring match). When any signal is present, the method MUST first
base64-decode the body when the call-log response's `encoding` field is
`"base64"`, then gunzip it via `gzdecode()` before any parse attempt.

When `Synchronization.sourceConfig.format === "jsonl"`, the engine MUST NOT
hold a streamed response body in memory (a body an in-process source returns on
the call log is written to the temporary file first). It MUST stream the response to a
temporary file through the call engine's `sink`, read that file back one
line at a time (gzip-compressed or plain), decode each non-empty line
independently, and skip malformed or non-array lines rather than abort. One
run MUST read at most one batch of `sourceConfig.pageSize` records (default
5,000): batch N holds records `(N - 1) * pageSize` up to `N * pageSize`. The
next batch MUST be persisted in the synchronization's `currentPage`, and
returns to 1 after the last batch. Only a run that read the whole file from
its first record is a complete fetch; every other batch MUST be reported
incomplete with `failureReason: "batch_limit_reached"`, so the deletion
pass never runs on part of the source (REQ-009). A JSONL source larger than
one batch therefore never runs the disappearance pass: a record removed
upstream is not removed here. A `batch_limit_reached` run is expected, so it
MUST NOT log the fetch-incomplete warning or dispatch the deletion-guarded
event; its deletion guard reads `batch_run`. A failed download MUST be
incomplete and keep its batch, and MUST NOT report `resume`, so its job waits
for its own interval. Each download's version (the ETag, else Last-Modified
with Content-Length) MUST be kept in the synchronization's
`currentPageVersion`; when a batch after the first finds another version, the
file changed under the cursor, and the run MUST log it and start the cycle
again at batch 1 of the new file. A source that sends neither header cannot
show a change, and its cursor is used as is. The temporary file MUST be removed when the
batch has been read. The records MUST pass through the existing
`getAllObjectsFromArray()` / `resultsPosition` extraction unchanged.

An endpoint identified as a `.tar.gz`/`.tar` archive (by the same
endpoint-suffix check) MUST short-circuit with a logged warning and an
empty result, for a `format: "jsonl"` synchronization too, before anything
is downloaded; that batch is incomplete and keeps its cursor. A source presenting none of these signals MUST take the
exact pre-existing JSON-then-XML-fallback code path, unchanged.


#### Scenario: gzip-compressed JSONL bulk file is decompressed and parsed line-by-line
@e2e exclude a pure data rule (a gzip JSONL bulk file decompressed and parsed line by line) with no screen of its own; asserted by PHPUnit

- **GIVEN** a source whose endpoint is `.gz`-suffixed (or answers
  `application/gzip`, or has `configuration.decompress: "gzip"`)
- **AND** `sourceConfig.format` is `"jsonl"`
- **WHEN** the synchronization runs
- **THEN** the gzip file is read decompressed, one line at a time, each
  non-empty line parsed as one JSON record
- **AND** a blank line between two records does not drop the record that follows it

#### Scenario: JSONL parsing works without gzip
@e2e exclude a pure data rule (a plain JSONL body parsed one record per line) with no screen of its own; asserted by PHPUnit

- **GIVEN** a source with `sourceConfig.format: "jsonl"` and a plain
  (uncompressed) line-delimited JSON body
- **WHEN** the synchronization runs
- **THEN** each line is parsed as one record, identically to the gzip case
- **AND** a body a source answered in-process, on the call log rather than
  through the sink, is read the same way

#### Scenario: a large gzip JSONL file is read with bounded memory
@e2e exclude a memory property (a large gzip JSONL file streamed to a temporary file with bounded memory) not observable in a page; asserted by PHPUnit

- **GIVEN** a synchronization with `sourceConfig.format: "jsonl"` and a gzip
  body that decompresses to far more than PHP's memory limit allows
- **WHEN** the synchronization runs
- **THEN** the body is streamed to a temporary file and read one line at a time
- **AND** memory use does not grow with the size of the file
- **AND** the temporary file is gone after the run

#### Scenario: a gzip page that is not streamed unpacks within a cap

- **GIVEN** a gzip body read in memory (not a `format: "jsonl"` stream) that
  unpacks to more than the source's `configuration.decompressMaxBytes`
  (default 128 MiB)
- **WHEN** the page is read
- **THEN** the page fails with a warning naming the endpoint and the cap
- **AND** the process does not run out of memory, and the fetch is not read
  as complete (#2434)
- @e2e exclude covered by `tests/Unit/Service/SynchronizationFetchSinglePageTest.php::testAGzipPageOverTheCapFails` (phpunit); the page fails with no objects and a warning carrying endpoint and max (gzdecode is called with the cap)

#### Scenario: one run reads one batch and the next run resumes
@e2e exclude a background job rule (one run reading one JSONL batch and the next resuming at currentPage) with no screen of its own; asserted by PHPUnit

- **GIVEN** a JSONL file of five records and `sourceConfig.pageSize: 2`
- **WHEN** three runs follow each other
- **THEN** they read records 1-2, 3-4 and 5
- **AND** `currentPage` is 2, then 3, then 1
- **AND** a blank or malformed line does not shift a batch boundary

#### Scenario: a batch of a larger file deletes nothing

- **GIVEN** a JSONL file larger than one batch and existing contracts for
  records outside the batch
- **WHEN** a run reads one batch
- **THEN** the fetch is incomplete with `failureReason: "batch_limit_reached"`
- **AND** the deletion pass does not run, its guard reads `batch_run`, and no
  fetch-incomplete warning is logged
- **AND** the run result carries `resume: {page, reason}`
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceFetchCompletenessTest.php::testJsonlBatchRunBlocksDeletionAndPersistsTheNextBatch` (phpunit); backend behaviour with no browser surface

#### Scenario: a file larger than one batch never runs the disappearance pass
@e2e exclude a background job rule (a multi-batch JSONL cycle never running the disappearance pass) with no screen of its own; asserted by PHPUnit

- **GIVEN** a JSONL file larger than one batch, and a contract for a record
  that is no longer in the file
- **WHEN** every batch of a cycle has run
- **THEN** no run deleted that record's target

#### Scenario: the file changes between two batches
@e2e exclude an external system (a JSONL file whose ETag changes between batches restarting the cycle) with no screen of its own; asserted by PHPUnit

- **GIVEN** batch 1 of a cycle read a file with ETag `"a"`
- **WHEN** the run for batch 2 downloads the file and it answers ETag `"b"`
- **THEN** the run reads batch 1 of the new file, logs the restart, and the
  next batch is 2

#### Scenario: a failed download does not come back on the next tick
@e2e exclude a background job rule (a 503 download keeping currentPage without a resume on the next tick) with no screen of its own; asserted by PHPUnit

- **GIVEN** a synchronization at batch 4 whose download answers 503
- **WHEN** the run ends
- **THEN** `currentPage` stays 4 and the result carries no `resume`

#### Scenario: a file that fits one batch is a complete fetch
@e2e exclude a pure data rule (a JSONL file within one batch reporting a complete fetch) with no screen of its own; asserted by PHPUnit

- **GIVEN** a JSONL file no larger than one batch
- **WHEN** a run reads it from its first record
- **THEN** the fetch is complete and `currentPage` stays 1

#### Scenario: gzip decompression works independently of JSONL, for an ordinary JSON body
@e2e exclude a PHP service call (fetchSinglePageData() gunzipping an ordinary JSON body) with no screen of its own; asserted by PHPUnit

- **GIVEN** a source with no `format` override, a gzip-compressed response
  body, and a `resultsPosition` pointing at a nested array
- **WHEN** `fetchSinglePageData()` runs
- **THEN** the body is gunzipped and then parsed as ordinary whole-document
  JSON through the pre-existing `resultsPosition` extraction

#### Scenario: a `.tar.gz` endpoint is refused with a logged warning, not silently mis-parsed
@e2e exclude a PHP service call (fetchSinglePageData() refusing a .tar.gz endpoint with a logged warning) with no screen of its own; asserted by PHPUnit

- **GIVEN** a source whose endpoint identifies a `.tar.gz`/`.tar` archive
- **WHEN** `fetchSinglePageData()` runs
- **THEN** a warning is logged naming the endpoint
- **AND** the method returns an empty `objects`/`result` pair without
  attempting to gunzip-then-parse the tar byte stream

#### Scenario: a JSONL synchronization refuses a `.tar.gz` endpoint too
@e2e exclude a pure data rule (a JSONL synchronization refusing a .tar.gz endpoint without downloading) with no screen of its own; asserted by PHPUnit

- **GIVEN** a synchronization with `sourceConfig.format: "jsonl"` whose
  endpoint identifies a `.tar.gz` archive
- **WHEN** the synchronization runs
- **THEN** a warning is logged once, nothing is downloaded, no objects are
  returned, and the fetch is incomplete with the batch kept

#### Scenario: a source with none of the new signals is unaffected
@e2e exclude a PHP service call (fetchSinglePageData() unchanged for a plain JSON or XML body) with no screen of its own; asserted by PHPUnit

- **GIVEN** a source with an ordinary JSON (or XML) body, no `.gz`/`.tar`
  suffix, no `application/gzip` Content-Type, no `configuration.decompress`,
  and no `sourceConfig.format`
- **WHEN** `fetchSinglePageData()` runs
- **THEN** the result is byte-identical to the pre-existing
  json_decode-then-simplexml-fallback behaviour

### Requirement: Markdown and HTML source extraction (REQ-007)

`SynchronizationService::fetchSinglePageData()` MUST detect
`Source.configuration.format === "markdown"` (case-insensitive) and, when
present, parse the response body as a markdown bullet list: each line
matching `- [Name](url) - description \`Tag1\` \`Tag2\`` (a leading
`-`/`*`/`+` list marker, a `[name](url)` link, and an optional trailing
free-text description followed by zero or more backtick-wrapped tags)
becomes one record with `name`, `url`, `description`, and a positional
`tags` array; a line that does not match this shape (a heading, blank line,
prose, or a link-less list item) MUST be skipped without aborting the page.

`fetchSinglePageData()` MUST also detect `Source.configuration.format ===
"html"` (case-insensitive) and, when present, extract records via CSS
selectors: `Source.configuration.htmlSelector` identifies the repeating
record container (each match becomes one record), and
`Source.configuration.htmlFields` (a `fieldName => selector` map) extracts
one value per field relative to that container — a selector suffixed with
`@attributeName` (e.g. `a@href`) MUST extract that DOM attribute instead of
the (default) trimmed text content. A `htmlSelector` matching nothing MUST
yield zero records; a `htmlFields` sub-selector matching nothing within a
container MUST yield a `null` value for that field, without aborting the
container or the page.

Both branches MUST feed their resulting records array through the existing
`getAllObjectsFromArray()` / `resultsPosition` extraction unchanged, and
both MUST be evaluated using `Source.configuration.format` (a per-source
property) — NOT `Synchronization.sourceConfig.format` (the existing,
distinct per-synchronization key REQ-006 uses for `"jsonl"`). A source
presenting neither `configuration.format` value MUST take the exact
pre-existing JSON-then-XML-fallback (and REQ-006 gzip/JSONL) code path,
unchanged.


#### Scenario: a markdown "awesome list" source is parsed into one record per list item

- **GIVEN** a source with `configuration.format: "markdown"`
- **AND** a response body containing markdown list items of the form
  `- [Name](url) - description \`Tag1\` \`Tag2\``, interspersed with
  headings, blank lines, and a link-less bullet
- **WHEN** `fetchSinglePageData()` runs
- **THEN** each matching list item becomes one record with the correct
  `name`, `url`, `description`, and `tags` (an array of 0 or more entries)
- **AND** the non-matching lines produce no records and do not raise an
  error
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceTest.php::testMarkdownSourceParsesAwesomeListItemsIntoRecords` (phpunit); name, url, description and 0..n tags per item, headings and the link-less bullet give no record and no error

#### Scenario: an HTML source extracts records via CSS selectors, including attribute values
@e2e exclude a PHP service call (fetchSinglePageData() extracting HTML records via CSS selectors) with no screen of its own; asserted by PHPUnit

- **GIVEN** a source with `configuration.format: "html"`, a
  `configuration.htmlSelector` matching a repeating row/card element, and
  `configuration.htmlFields` mapping field names to selectors — at least one
  of which uses the `selector@attr` syntax
- **WHEN** `fetchSinglePageData()` runs
- **THEN** one record is returned per matched container
- **AND** each field is populated with either the sub-selected node's
  trimmed text content, or — for a `selector@attr` field — the named
  attribute's value

#### Scenario: a markdown list item pointing at an in-document anchor or relative URL is skipped
@e2e exclude a PHP service call (fetchSinglePageData() skipping markdown list items with anchor or relative URLs) with no screen of its own; asserted by PHPUnit

- **GIVEN** a source with `configuration.format: "markdown"`
- **AND** a response body containing a `- [Name](url)` list item whose `url`
  is an in-document anchor (e.g. `#software`) or otherwise carries no URI
  scheme (a relative link) — the shape of a table-of-contents entry or a
  "back to top" navigation link, as opposed to a data record
- **WHEN** `fetchSinglePageData()` runs
- **THEN** that list item produces no record
- **AND** a sibling list item whose `url` is an absolute URI (carries a
  scheme, e.g. `https://...`) still produces its record unaffected
- **AND** no error is raised

#### Scenario: a source with neither new `format` value is unaffected
@e2e exclude a PHP service call (fetchSinglePageData() unchanged when format is neither markdown nor html) with no screen of its own; asserted by PHPUnit

- **GIVEN** a source with `configuration.format` absent, or set to
  anything other than `"markdown"`/`"html"`
- **WHEN** `fetchSinglePageData()` runs
- **THEN** the result is byte-identical to the pre-existing behaviour
  (REQ-002's JSON/XML parsing, and REQ-006's gzip/JSONL handling where
  applicable)

**Notes:**

- `tags` is intentionally positional and unlabelled — this requirement does
  not assign semantic meaning to tag position (e.g. "position 0 is always a
  license"). A source's downstream mapping/rules configuration is
  responsible for naming positional tags, not the fetch-engine parser.
- The markdown line pattern is a single built-in regex tuned to the
  awesome-selfhosted README shape; it is not source-configurable in this
  requirement (no second markdown-shaped source was in scope to validate a
  configurable pattern against).
- Methods added: `parseMarkdownResponse()`, `parseHtmlResponse()`,
  `extractHtmlField()` (all private, alongside the existing
  `fetchSinglePageData()`). Uses `Symfony\Component\DomCrawler\Crawler`
  (`symfony/dom-crawler` + `symfony/css-selector`, pinned `^7.2` for PHP 8.3
  compatibility).

### Requirement: Incremental sync mode selects a cursor-filtered fetch request (REQ-016)

`SynchronizationService` SHALL support `syncMode: incremental` on a
Synchronization, in addition to the existing (default, unchanged) `full`
mode. When `syncMode` is `incremental` and `sourceType` is `api`,
`getAllObjectsFromApi()` MUST make the Synchronization's stored
`cursorWatermark` — or an empty string when no watermark has been set yet —
available as a `cursor` key in the Twig context already passed to
`MappingService::renderTemplateString()` when rendering `sourceConfig.endpoint`
(alongside the existing `data` key). `getAllObjectsFromApi()` MUST also
apply the identical `{{`/`}}`-presence-detection-then-`renderTemplateString()`
treatment already used for `sourceConfig.endpoint` to each scalar value in
`sourceConfig.query`, using the same `['data' => ..., 'cursor' => ...]`
context, so a source that takes its cursor as a query parameter rather than
an endpoint path segment can also reference `{{ cursor }}`. A Synchronization
with `syncMode` absent or `full` MUST take the exact pre-existing code path —
no `cursor` context key is added and `sourceConfig.query` values are passed
through unrendered, unchanged from current behavior.


#### Scenario: an incremental run injects the stored watermark into a templated endpoint
@e2e exclude a PHP service call (getAllObjectsFromApi() rendering the stored watermark into a templated endpoint) with no screen of its own; asserted by PHPUnit

- GIVEN a Synchronization with `syncMode: incremental`, `sourceConfig.endpoint:
  ".../items?updatedAfter={{ cursor }}"`, and a stored `cursorWatermark` of
  `"2026-07-01T00:00:00Z"`
- WHEN `getAllObjectsFromApi()` runs
- THEN the rendered request endpoint is
  `.../items?updatedAfter=2026-07-01T00:00:00Z`

#### Scenario: an incremental run injects the stored watermark into a templated query parameter
@e2e exclude a PHP service call (getAllObjectsFromApi() rendering the stored watermark into a templated query parameter) with no screen of its own; asserted by PHPUnit

- GIVEN a Synchronization with `syncMode: incremental`,
  `sourceConfig.query.updatedAfter: "{{ cursor }}"`, and a stored
  `cursorWatermark` of `"42"`
- WHEN `getAllObjectsFromApi()` runs
- THEN the outbound request's `updatedAfter` query parameter is rendered to
  `"42"` before the call is made

#### Scenario: an incremental run with no prior watermark passes an empty cursor
@e2e exclude a PHP service call (getAllObjectsFromApi() rendering an empty cursor on a first incremental run) with no screen of its own; asserted by PHPUnit

- GIVEN a Synchronization with `syncMode: incremental` and no
  `cursorWatermark` set (its first-ever incremental run)
- WHEN `getAllObjectsFromApi()` runs
- THEN `{{ cursor }}` renders to an empty string
- AND a source whose default/fallback (e.g. `{{ cursor|default('1970-01-01')
  }}`, a plain Twig filter requiring no engine change) treats an empty
  cursor as "everything" receives an effectively full fetch on this first
  incremental run

#### Scenario: a full-mode run is unaffected
@e2e exclude a PHP service call (getAllObjectsFromApi() adding no cursor context in full mode) with no screen of its own; asserted by PHPUnit

- GIVEN a Synchronization with `syncMode` absent or `full`
- WHEN `getAllObjectsFromApi()` runs
- THEN the Twig context passed to `sourceConfig.endpoint` templating
  contains only `data` (no `cursor` key), and `sourceConfig.query` values
  are used exactly as configured, byte-identical to pre-existing behavior

**Notes:**

- This requirement extends the fetch-request-shaping mechanics of REQ-002
  (source object fetching and pagination) for the `api` branch only; it does
  not change REQ-002's pagination, rate-limiting, or next-page resolution
  behavior.
- `sourceConfig.cursorField` (a dotted-path lookup mirroring REQ-003's
  `idPosition`/`getOriginId()` convention) identifies which field of a
  fetched record is the comparable cursor value; it is read by REQ-017's
  watermark computation, not by this requirement.
- Methods: `getAllObjectsFromApi()` (extended), `MappingService::
  renderTemplateString()` (reused, unchanged).

### Requirement: Cursor watermark advances only after a complete, successful fetch (REQ-017)

`synchronizeExternToIntern()` MUST, for a Synchronization with `syncMode:
incremental`, compute a new high-watermark value from the fetched records'
configured `sourceConfig.cursorField` and persist it as the Synchronization's
`cursorWatermark` **only when** that run's fetch was marked complete per
REQ-009 (`fetchInfo.complete === true`) **and** no `TooManyRequestsHttpException`
was thrown during the fetch — the same `$fetchComplete` computation REQ-010
already performs at the same point in the method. When the fetch was
incomplete for any reason (partial pagination, a failed page, a rate-limit
response, or the pagination safety cap), the system MUST NOT persist any
change to `cursorWatermark`, so the next run retries from the same
watermark rather than silently skipping the unfetched remainder. A run
invoked with `isTest: true` MUST NOT persist a watermark change regardless
of fetch completeness, consistent with REQ-011 (test runs make no writes).
A record whose configured `cursorField` resolves to `null` MUST cause the
run to throw, mirroring REQ-003's `getOriginId()` behavior for a missing
`idPosition` — silently computing a watermark from an incomplete field
would risk producing an incorrect (too-low) high-watermark that
permanently skips sibling records on every subsequent run.


#### Scenario: watermark advances after a complete fetch

- GIVEN a Synchronization with `syncMode: incremental`,
  `sourceConfig.cursorField: "updatedAt"`, and a fetch that completes
  successfully, returning records with `updatedAt` values up to
  `"2026-07-15T09:00:00Z"`
- WHEN `synchronizeExternToIntern()` finishes the run
- THEN the Synchronization's `cursorWatermark` is persisted as
  `"2026-07-15T09:00:00Z"`
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceIncrementalCursorTest.php::testWatermarkAdvancesAfterCompleteFetch` (phpunit); backend behaviour with no browser surface

#### Scenario: watermark does not advance after a page failure mid-fetch

- GIVEN a Synchronization with `syncMode: incremental` and an existing
  `cursorWatermark` of `"2026-07-01T00:00:00Z"`
- WHEN a run's fetch is marked incomplete (REQ-009) because page 2 of 3
  returned HTTP 500
- THEN the Synchronization's `cursorWatermark` remains
  `"2026-07-01T00:00:00Z"` after the run, unchanged
- AND the next run requests records with `cursor` still resolving to
  `"2026-07-01T00:00:00Z"`
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceIncrementalCursorTest.php::testWatermarkDoesNotAdvanceAfterIncompleteFetch` (phpunit); backend behaviour with no browser surface

#### Scenario: watermark does not advance after a 429 rate-limit

- GIVEN a Synchronization with `syncMode: incremental`
- WHEN the source returns HTTP 429 on the first page of a run
- THEN the run's fetch is treated as incomplete (REQ-009)
- AND the Synchronization's `cursorWatermark` is not modified
- AND the caller still receives the `TooManyRequestsHttpException` as before
  (REQ-010's existing behavior for the deletion side is unchanged; this
  requirement adds the equivalent guarantee for the watermark side)
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceIncrementalCursorTest.php::testWatermarkDoesNotAdvanceAfterRateLimit` (phpunit); backend behaviour with no browser surface

#### Scenario: watermark does not advance for a test run even when the fetch is complete

- GIVEN a Synchronization with `syncMode: incremental`
- WHEN `POST .../synchronizations/{id}/test` runs and its fetch completes
  successfully
- THEN the Synchronization's persisted `cursorWatermark` is unchanged
  (REQ-011: test runs persist no Synchronization state)
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceIncrementalCursorTest.php::testWatermarkDoesNotAdvanceForTestRun` (phpunit); backend behaviour with no browser surface

#### Scenario: a record missing the configured cursorField throws rather than silently computing a wrong watermark
@e2e exclude an external system (a fetched record missing the configured cursorField making the run throw) with no screen of its own; asserted by PHPUnit

- GIVEN a Synchronization with `syncMode: incremental` and
  `sourceConfig.cursorField: "updatedAt"`
- WHEN a fetched record has no value at the `updatedAt` path
- THEN the run throws an `Exception` naming the missing cursor field
- AND no `cursorWatermark` change is persisted for that run

**Notes:**

- This requirement composes directly with REQ-009/REQ-010's existing
  `$fetchComplete` computation in `synchronizeExternToIntern()` — it does
  not introduce a second completeness signal.
- Watermark computation takes the maximum `cursorField` value across all
  fetched records in the run (not the last record processed), so
  out-of-order pagination or concurrent per-page fetching (REQ-002's
  optimized parallel mode) cannot regress the watermark.
- Methods added: `computeCursorWatermark()` (private, alongside the
  existing `getOriginId()`/`hashObject()` identity helpers).

### Requirement: Deletion garbage-collection never runs for an incremental sync (REQ-018)

`synchronizeExternToIntern()` MUST NOT invoke `deleteInvalidObjects()` for
any run whose Synchronization has `syncMode: incremental` — unconditionally,
regardless of that run's fetch-completeness (REQ-009), the computed
deletion ratio (REQ-010), or an explicit `forceDeletion` override. An
incremental fetch is, by construction, a filtered subset of the source; the
absence of a target id from `$synchronizedTargetIds` on an incremental run
is not evidence that the corresponding source record was deleted — it may
simply be outside the cursor filter. `deleteInvalidObjects()` MUST also
independently refuse to run when passed a Synchronization whose `syncMode`
is `incremental`, regardless of caller, so a future caller that invokes it
directly (bypassing `synchronizeExternToIntern()`'s gate) cannot
accidentally delete against a partial incremental fetch. On this refusal,
`deleteInvalidObjects()` MUST log a warning-level message and dispatch a
`SynchronizationDeletionGuardedEvent` with `reason: incremental_mode`,
mirroring its existing `fetch_incomplete`-reason guard (REQ-010), and MUST
return `0`.


#### Scenario: incremental mode blocks deletion even on a complete fetch

- GIVEN a Synchronization with `syncMode: incremental`, 100 existing
  contracts, and a run whose fetch completes successfully but — because it
  is cursor-filtered — returns only 5 changed records
- WHEN `synchronizeExternToIntern()` reaches its cleanup stage
- THEN `deleteInvalidObjects()` is not invoked
- AND 0 objects are deleted
- AND the run's `result.objects.deletionGuard` records
  `reason: incremental_mode`
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceIncrementalDeletionGuardTest.php::testIncrementalModeBlocksDeletionEvenOnCompleteFetch` (phpunit); backend behaviour with no browser surface

#### Scenario: forceDeletion cannot override the incremental-mode block

- GIVEN the same Synchronization as above
- WHEN the run is invoked with `forceDeletion: true`
- THEN deletion is still not invoked — `forceDeletion` only overrides
  REQ-010's ratio guard on a `full`-mode run and has no effect on this
  unconditional incremental-mode block
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceIncrementalDeletionGuardTest.php::testForceDeletionCannotOverrideIncrementalModeBlock` (phpunit); backend behaviour with no browser surface

#### Scenario: deleteInvalidObjects() called directly against an incremental Synchronization still refuses
@e2e exclude a PHP service call (deleteInvalidObjects() invoked directly on an incremental synchronization returning 0) with no screen of its own; asserted by PHPUnit

- GIVEN a Synchronization with `syncMode: incremental`
- WHEN `deleteInvalidObjects()` is invoked directly (not via
  `synchronizeExternToIntern()`) with `fetchComplete: true` and
  `forceDeletion: true`
- THEN it still returns `0` and deletes nothing
- AND a warning is logged and a `SynchronizationDeletionGuardedEvent` with
  `reason: incremental_mode` is dispatched

#### Scenario: the deleteRestriction single-object delete path is unaffected
@e2e exclude a background event (an ObjectDeletedEvent single-object delete on an incremental synchronization) with no screen of its own

- GIVEN an OpenRegister `ObjectDeletedEvent` triggers a synchronization run
  with `mutationType: delete` and `sourceConfig.restrictDeletion: true`
  against a Synchronization with `syncMode: incremental`
- WHEN `synchronizeExternToIntern()` runs
- THEN the single-object delete path (`$data !== null && $mutationType ===
  'delete'`) is taken — this path never calls `deleteInvalidObjects()`'s
  bulk source-diff branch regardless of `syncMode`, so this requirement
  introduces no new behavior here; it is called out only to confirm the
  event-driven single-object delete is not accidentally caught by this
  guard

**Notes:**

- This requirement composes with, and takes priority over, REQ-010's
  ratio/`forceDeletion` guard: the `syncMode` check happens first and
  unconditionally, before REQ-010's `fetchComplete`/ratio logic is ever
  reached, for an incremental Synchronization.
- Restoring deletion-based garbage collection for a Synchronization
  currently in `incremental` mode requires explicitly switching its
  `syncMode` back to `full` — REQ-019's reset-cursor action does not do
  this (see REQ-019).
- Methods: `deleteInvalidObjects()` (extended with the new guard clause,
  ahead of its existing `fetchComplete === false` early return),
  `synchronizeExternToIntern()` (extended call-site check).

### Requirement: Reset-cursor action clears the stored watermark (REQ-019)

`SynchronizationsController` MUST expose `POST
/api/synchronizations/{id}/reset-cursor`, which clears the target
Synchronization's `cursorWatermark` (to `null`/absent) and persists that
change, without altering `syncMode` or any other Synchronization field.
This action MUST NOT itself delete, create, or update any target object or
`SynchronizationContract` — it only clears stored cursor state. Following a
reset, the Synchronization's next run resolves `{{ cursor }}` to an empty
string (REQ-016's "no prior watermark" case), which — for a source whose
templated request treats an absent cursor as unfiltered — yields a
full-equivalent fetch that re-evaluates every currently-reachable source
record for create/update via the existing hash-diff contract mechanism
(REQ-003). This action MUST NOT re-enable `deleteInvalidObjects()` for that
Synchronization: REQ-018's guard is keyed on `syncMode`, not on cursor
state, and a reset-cursor call does not change `syncMode`.


#### Scenario: reset-cursor clears the watermark

- GIVEN a Synchronization with `syncMode: incremental` and
  `cursorWatermark: "2026-07-10T00:00:00Z"`
- WHEN `POST /api/synchronizations/{id}/reset-cursor` is called
- THEN the Synchronization's `cursorWatermark` is persisted as
  `null`/absent
- AND `syncMode` remains `incremental`, unchanged
- @e2e exclude covered by `tests/Unit/Controller/SynchronizationsControllerResetCursorTest.php::testResetCursorClearsWatermarkAndReturnsUpdatedPayload` (phpunit); backend behaviour with no browser surface

#### Scenario: the next run after a reset requests an unfiltered fetch
@e2e exclude a PHP service call (getAllObjectsFromApi() rendering an empty cursor after a reset) with no screen of its own; asserted by PHPUnit

- GIVEN a Synchronization whose `cursorWatermark` was just cleared via
  reset-cursor, with `sourceConfig.endpoint: ".../items?updatedAfter={{
  cursor }}"`
- WHEN the next `synchronize()` run's `getAllObjectsFromApi()` executes
- THEN the rendered endpoint is `.../items?updatedAfter=` (empty cursor
  value)

#### Scenario: reset-cursor does not perform or re-enable deletion

- GIVEN a Synchronization with `syncMode: incremental` and 100 existing
  contracts
- WHEN `POST /api/synchronizations/{id}/reset-cursor` is called, and then
  the Synchronization's next run executes and — because the source
  honored the empty cursor — refetches all currently-existing source
  records
- THEN `reset-cursor` itself deletes nothing
- AND the subsequent run also does not invoke `deleteInvalidObjects()`
  (REQ-018 still applies — `syncMode` is still `incremental`)
- AND restoring deletion detection requires a separate, explicit change of
  `syncMode` to `full`
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceResetCursorTest.php::testResetCursorDeletesNothingAndTheNextRunStillDoesNotDelete` (phpunit); the reset saves only the synchronization, the next complete fetch's deletion pass against 100 contracts is refused as incremental_mode, and only syncMode full lifts that refusal

#### Scenario: a missing synchronization id returns 404
@e2e exclude an HTTP contract (404 on POST /api/synchronizations/{id}/reset-cursor for an unknown id) with no screen of its own; asserted by Newman

- GIVEN no Synchronization exists with the given `id`
- WHEN `POST /api/synchronizations/{id}/reset-cursor` is called
- THEN the response is `404`, mirroring the existing `run()`/`test()`
  action's not-found handling

**Notes:**

- This action follows the existing `activate`/`deactivate`/`run`/`test`
  action-route convention on `SynchronizationsController`
  (`/api/synchronizations/{id}/<action>`, `POST`).
- **SECURITY:** per REQ-005's existing, pre-existing IDOR note on this
  controller, `reset-cursor` inherits the same `@NoAdminRequired` +
  `@NoCSRFRequired` + no-per-object-ownership-guard posture as every other
  action on `SynchronizationsController` today. This is observed,
  pre-existing behavior this change does not alter or worsen (clearing a
  watermark is a low-severity action relative to `run`/`test`/`execute`
  already available on the same unguarded surface) — flagged for the same
  future authorization follow-up already noted under REQ-005, not
  addressed here.
- Methods added: `SynchronizationsController::resetCursor()`.

### Requirement: `nextcloud-form` source dispatch (REQ-020)

`SynchronizationService::getAllObjectsFromSource()` MUST dispatch
`sourceType: nextcloud-form` to the Forms source adapter (see
`nextcloud-forms-connector` REQ-002) instead of falling through with no
matching `case`. `SynchronizationService::updateTarget()` MUST NOT gain a
`nextcloud-form` branch — a synchronization configured with
`targetType: nextcloud-form` MUST continue to throw `Unsupported target
type: nextcloud-form`, unchanged from the base spec's existing `default`
branch behaviour (`nextcloud-forms-connector` REQ-002 explicitly excludes a
target/write direction).


#### Scenario: source fetch dispatches to the Forms adapter

- **GIVEN** a synchronization with `sourceType: nextcloud-form`
- **WHEN** `getAllObjectsFromSource()` runs
- **THEN** the Forms source adapter is invoked and its returned submissions
  are used as the fetched objects, exactly as the `api` branch returns
  `getAllObjectsFromApi()`'s result
- @e2e exclude covered by `tests/Unit/Service/SynchronizationSourceReadHelpersTest.php::testFormSourceDispatchesToTheFormsAdapter` (phpunit); a nextcloud-form source calls the Forms adapter's fetchAllSubmissions once and returns every submission unchanged

#### Scenario: nextcloud-form is not a recognised target type

- **GIVEN** a synchronization with `targetType: nextcloud-form`
- **WHEN** `updateTarget()` runs
- **THEN** it throws `Unsupported target type: nextcloud-form`, identical
  in shape to any other unrecognised target type (unlike
  `nextcloud-table`, which REQ-014 explicitly carves out as a recognised
  target)
- @e2e exclude covered by `tests/Integration/Forms/FormsSyncIntegrationTest.php::testTargetTypeNextcloudFormStillThrowsUnsupported` (phpunit); backend behaviour with no browser surface

#### Scenario: an unrecognised source type remains a silent no-op, unchanged

- **GIVEN** a synchronization with `sourceType: some-future-type` that is
  neither `register/schema`, `api`, `database`, `nextcloud-table`, nor
  `nextcloud-form`
- **WHEN** `getAllObjectsFromSource()` runs
- **THEN** the `switch` matches no `case` and an empty array is returned,
  identical to the base spec REQ-002's documented no-op behaviour for
  `register/schema`/`database` — this requirement does not change that
  fallthrough behaviour for any type outside `nextcloud-form`
- @e2e exclude covered by `tests/Unit/Service/SynchronizationSourceReadHelpersTest.php::testAnUnrecognisedSourceTypeIsASilentNoOp` (phpunit); some-future-type returns [] with no lookup and no adapter call

### Requirement: Mid-run progress is observable without slowing the run (REQ-022)

A synchronization run SHALL record how far it has got **while it is still
running**, in a dedicated `openconnector`/`synchronization_run` record, because
none of the pre-existing surfaces can answer that question: `synchronization.status`
is null on every synchronization, no `execution_trace` row is `running`
mid-flight, and `synchronization_log` is built in memory and persisted once at
the end on an `appendOnly`/`immutable` schema that refuses an update outright.

Recording SHALL be opt-outable by the caller, and SHALL NOT make the run it
describes measurably slower or fail it:

- Intermediate progress SHALL be **time-throttled**, at most one write per
  `THROTTLE_SECONDS` (2.0 s), NOT throttled per N objects — a per-N rule writes
  200x more on a 20,000-object corpus than on a 100-object one, while a time
  rule writes the same amount on both, which is the property that makes it safe
  on the corpora that matter.
- The record SHALL be **constant-size** (every field a scalar), so write cost
  does not grow with the run.
- Writes SHALL use the cheap save path (`_rbac`, `_multitenancy`, `_validation`
  off, `silent` on).
- A failed progress write SHALL NOT fail the run, and SHALL NOT be silent: the
  failure count SHALL be carried on the final record as `progressWriteFailures`.
- The number of writes actually issued SHALL be readable, so a throttle that
  never fired can be told apart from a throttle that worked — both otherwise
  report zero overhead.

The terminal write SHALL NOT be throttled: a finished run that stayed `running`
reads as hung to every watcher.


#### Scenario: a run opens a progress record and closes it with a terminal status

- **GIVEN** progress recording is enabled for a synchronization
- **WHEN** the run starts
- **THEN** one `synchronization_run` record is created with `status: running`,
  `startedAt`, and zeroed counters
- **AND WHEN** the run completes
- **THEN** the same record is updated with the terminal status, `finishedAt`,
  and the final counters — unthrottled, so the record is never left `running`
- @e2e exclude covered by `tests/Unit/Service/SynchronizationRunProgressServiceCoverageTest.php::testARunOpensARunningRecordAndClosesTheSameOneUnthrottled` (phpunit); start() creates one synchronization_run record with status running, startedAt and zeroed counters; finish() inside the throttle window still writes, to the same run uuid, the terminal status, finishedAt and the final counters

#### Scenario: progress recording can be switched off entirely
@e2e exclude no screen exists yet for switching off synchronization_run progress recording; asserted by PHPUnit

- **GIVEN** a run started with progress recording disabled
- **WHEN** progress is reported and the run finishes
- **THEN** no `synchronization_run` record is created
- **AND** every later report and the terminal close are the same no-op, so a
  caller cannot start a run it then never closes

#### Scenario: reporting more often than the throttle does not write more often
@e2e exclude a timing property (at most one progress write per THROTTLE_SECONDS) not observable in a page; asserted by PHPUnit

- **GIVEN** a run reporting progress per object
- **WHEN** many objects are processed inside one throttle window
- **THEN** at most one intermediate write is issued per `THROTTLE_SECONDS`
- **AND** the in-memory counters still carry every reported value, so the next
  write that does happen is not missing them

#### Scenario: a progress write that fails is counted, not swallowed
@e2e exclude a storage rule (a rejected progress write counted in progressWriteFailures without failing the run) with no screen of its own; asserted by PHPUnit

- **GIVEN** the object service rejects a progress write mid-run
- **WHEN** the run continues and finishes
- **THEN** the run itself succeeds
- **AND** the final record reports the number of failed progress writes rather
  than presenting itself as a healthy recording

### Requirement: File fetching can be deferred off the synchronization request (REQ-023)

A source SHALL be able to opt into fetching its objects' files **outside** the
synchronization request, via `configuration.fileFetchMode: async` (default
`sync`, which keeps the existing in-request behaviour unchanged).

This exists because the in-request path is not actually asynchronous:
`startAsyncFileFetching()` calls `executeAsyncFileFetching()` inline, so
"fire-and-forget" there means *errors are swallowed*, not *work is deferred* —
every download and every save happens while the caller's HTTP request is still
open. Measured: 7,507 ms for a run with no files against 17,256 ms with 40, even
with the fetch window fully parallel (REQ-004's concurrency does not remove the
wall-clock, it only bounds it).

When the mode is `async` the system SHALL enqueue one one-shot `QueuedJob` per
object instead of fetching inline, so the synchronization returns as soon as its
objects are written and the files arrive afterwards on the cron worker. Each
deferred job SHALL:

- Carry the config, endpoint, object id and rule id it needs in its argument.
- **Drop the job with a logged reason** when that argument is absent or
  incomplete, rather than proceeding on partial input.
- **Contain its own failures**: a fetch that throws SHALL be logged and SHALL
  NOT take the worker down, because the next job in the queue is another
  object's.

@e2e exclude backend deferred file-fetch queueing and cron execution — covered by PHPUnit, not browser UI

#### Scenario: an async source returns before its files are fetched
@e2e exclude a background job (fileFetchMode async queueing one deferred file-fetch QueuedJob per object) with no screen of its own

- **GIVEN** a source configured with `fileFetchMode: async`
- **WHEN** a synchronization writes its objects
- **THEN** the run returns without downloading any file
- **AND** one deferred fetch job is queued per object

#### Scenario: the default mode is unchanged
@e2e exclude a PHP service call (in-request file fetching when no fileFetchMode is set) with no screen of its own; asserted by PHPUnit

- **GIVEN** a source with no `fileFetchMode` set
- **WHEN** a synchronization processes an object with files
- **THEN** files are fetched in-request exactly as before, under REQ-004

#### Scenario: an incomplete job argument is dropped, not guessed
@e2e exclude a background job (a queued file-fetch job dropping an incomplete argument with a logged reason) with no screen of its own

- **GIVEN** a queued fetch job whose argument is not an array, or is missing
  config, endpoint, or object id
- **WHEN** the job runs
- **THEN** it records why it was dropped and performs no fetch

#### Scenario: one object's failed fetch does not affect the next
@e2e exclude a background job (a failed deferred file fetch logged while the worker continues) with no screen of its own

- **GIVEN** a queued fetch job whose fetch throws
- **WHEN** the job runs
- **THEN** the error is logged against that object id
- **AND** the worker continues with the next queued job

### Requirement: Change detection is independent of how a timestamp is typed (REQ-024)

The skip test SHALL compare timestamps by value, not by PHP's ordering of
whatever type each side happens to be. A `Mapping`'s `getUpdated()` is a
`DateTime`; a contract's `sourceLastChecked` is an ATOM **string**; PHP does not
order an object against a string, so the mapping-freshness clause was false for
every mapped synchronization and the skip branch could never be taken.

Consequence, measured on the 2000-dataset CKAN benchmark with identical source
data: **1854 skipped without a mapping, 0 skipped with one**, and a steady-state
run of 6.8 s against 17.7 s. Every object of every mapped synchronization was
rewritten on every run, forever.

When either side is absent or unparseable the comparison SHALL yield false, so
the run falls through to the update path. "Cannot prove it is older" must never
silently skip a write.


#### Scenario: a mapping older than the last check does not force an update
@e2e exclude a server-side computation (a mapping older than sourceLastChecked not forcing an update) with no screen of its own; asserted by PHPUnit

- **GIVEN** a contract whose `originHash` still matches the source
- **AND** a mapping whose `updated` is earlier than the contract's `sourceLastChecked`
- **WHEN** the object is processed
- **THEN** the run skips it, exactly as it would with no mapping at all

#### Scenario: a mapping changed since the last check still forces an update
@e2e exclude a server-side computation (a mapping newer than sourceLastChecked forcing a re-map and write) with no screen of its own; asserted by PHPUnit

- **GIVEN** the same unchanged contract
- **AND** a mapping whose `updated` is LATER than `sourceLastChecked`
- **WHEN** the object is processed
- **THEN** it is re-mapped and written — the freshness clause must keep working
  in the direction it was written for

#### Scenario: an unparseable timestamp does not skip a write
@e2e exclude a server-side computation (a missing or unparseable sourceLastChecked taking the update path) with no screen of its own; asserted by PHPUnit

- **GIVEN** a contract whose `sourceLastChecked` is missing or unparseable
- **WHEN** the object is processed
- **THEN** the run takes the update path rather than skipping

### Requirement: The flow synchronization steps claim the contract before the write (REQ-028)

When a synchronization runs as a flow, the contract step SHALL record each item's
target uuid in its contract before the item reaches the write, in the same way
the engine does under REQ-021, and the commit step SHALL record the uuid the
object was written under.

#### Scenario: the flow steps claim the contract before the write

- GIVEN a synchronization runs as a flow (`openconnector.contract`, then
  `openregister.object-write`, then `openconnector.contract-commit`)
- WHEN the contract step meets a source object without a contract
- THEN it claims the contract under the derived uuid, carrying a random target
  uuid and `targetLastAction: claimed`, before the item reaches the write
- AND the write's upsert creates the object under that target uuid
- AND the commit step updates that same contract with the uuid the object was
  written under
- AND a contract without a target uuid gets one saved before the write
- @e2e exclude covered by `tests/Unit/Flow/ContractMatchNodeTest.php::testOneBulkLookupDecidesTheWholePage`, `tests/Unit/Service/SynchronizationFlowGeneratorTest.php::testWriteStepEnumeratesTheMappingsOutputProperties` + `testTargetUuidIsComputedWithAnEmptyDefault`, `tests/Unit/Flow/ContractCommitNodeTest.php::testACreateCommitsTheClaimedContract` and `tests/Unit/Flow/ContractMatchNodeTest.php::testAContractWithoutTargetGetsOneBeforeTheWrite` (phpunit); a new origin id is claimed under its derived uuid with a random target uuid and targetLastAction claimed before the item leaves the step, the generated write step upserts matched on @self.uuid = contract.targetId, the commit step persists the claimed contract uuid with the written uuid as targetId, and a contract without a target gets one persisted before the write

#### Scenario: an item the flow cannot secure is not written

- GIVEN an item without an origin id, or whose contract cannot be saved
- WHEN the contract step runs
- THEN the item is left out of the write, with its reason in the log
- AND the other items on the page are written
- @e2e exclude covered by `tests/Unit/Flow/ContractMatchNodeTest.php::testItemsTheFlowCannotSecureAreLeftOutWithTheirReasonAndTheRestIsWritten` (phpunit); an id-less item and an item whose claim fails are left off the step's output with a logged reason each, and the third item goes on to the write

#### Scenario: an item an earlier step failed on is not committed

- GIVEN the write step failed on an item under `onError: continue`
- THEN the commit step does not commit it, so its contract stays claimed
- AND the fetch-file step passes it on without running the rule
- @e2e exclude covered by `tests/Unit/Flow/ContractCommitNodeTest.php::testAnItemAnEarlierStepFailedOnIsNotCommitted` (phpunit); backend behaviour with no browser surface

#### Scenario: a failed contract commit does not stop the page

- GIVEN the bulk contract commit of a page fails
- THEN the contracts are committed one by one
- AND each contract that still fails is stamped on its item with the reason
- AND under `onError: stop` the step raises that failure; otherwise the run goes on
- @e2e exclude covered by `tests/Unit/Flow/ContractCommitNodeTest.php::testAFailedBulkCommitRetriesPerContractAndContinues` (phpunit); backend behaviour with no browser surface

### Requirement: A contract is upserted on its own identity (REQ-025)

Persisting a `SynchronizationContract` SHALL key the upsert on the contract's
own identity, so that re-running a synchronization updates the contract it
already has rather than minting another one.

The identity is the payload's `uuid` when present, otherwise its `id` **when
that `id` is not numeric**. A contract read back from OpenRegister carries no
`uuid` property at all — its identity comes back AS `id`, and that `id` is a uuid
string. Reading `uuid` alone therefore produced a null upsert key and every save
created a new object.

Consequence, measured: four **distinct** contract objects for a single
`(synchronizationId, originId)`, one per run, each carrying an **identical**
`originHash` — so the source demonstrably had not changed. On the dev instance
`synchronization_contract` held **528,656** rows.

A numeric `id` SHALL still be refused as an upsert key and dropped from the
payload: it is a legacy identifier, not an OpenRegister one, and it would break
OpenRegister's `trim($object['id'])` upsert probe.


#### Scenario: re-running a synchronization does not multiply contracts

- **GIVEN** a synchronization that has already written a contract for an origin
- **WHEN** the synchronization runs again and that object takes the update path
- **THEN** the existing contract is updated in place
- **AND** the number of contracts for that `(synchronizationId, originId)` stays 1
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceOriginIdMatchingTest.php::testResyncSameOriginIdMatchesExistingContract` (phpunit); backend behaviour with no browser surface

#### Scenario: a contract read back from OpenRegister is upserted on its `id`
@e2e exclude a storage rule (a contract payload with a uuid id and no uuid upserted on that id) with no screen of its own; asserted by PHPUnit

- **GIVEN** a contract payload that carries `id` (a uuid string) and no `uuid`
- **WHEN** it is persisted
- **THEN** the save is keyed on that `id`

#### Scenario: a legacy numeric id is not used as an upsert key
@e2e exclude a storage rule (a legacy numeric contract id dropped rather than used as an upsert key) with no screen of its own; asserted by PHPUnit

- **GIVEN** a contract payload whose `id` is numeric and which has no `uuid`
- **WHEN** it is persisted
- **THEN** no upsert key is derived from it and `id` is dropped from the payload

### Requirement: Base data is distributed from one register to every consuming application (REQ-026)

Integriq SHALL support distributing base data from one central store: a synchronization pulls the data from its source into a register on a schedule, an endpoint serves that register to consuming applications, and every change to an object in it is published as a CloudEvent to the subscriptions that match. A consuming application SHALL be able to take a full read through the endpoint and then keep up through its subscription, without a separate copy per application in integriq.

#### Scenario: A new consuming application joins

- **GIVEN** a register filled by a scheduled synchronization and an endpoint that serves it
- **WHEN** a consuming application reads the endpoint and then registers a subscription on the register's events
- **THEN** it holds the current data, and every later change the synchronization writes reaches it as a CloudEvent
- @e2e exclude a chain of a scheduled synchronization, an endpoint and a push subscription across systems; covered by the Newman collection's synchronization, endpoint and events folders, not by one page

#### Scenario: A source record changes

- **GIVEN** an object in the register that two applications subscribe to
- **WHEN** the next synchronization run writes a changed value from the source
- **THEN** both subscriptions receive one CloudEvent for that object's update
- @e2e exclude event delivery to outside subscribers has no page; covered by the events-cloudevents fan-out tests

### Requirement: Synchronization conditions skip records (REQ-SCB-009)

A synchronization MAY carry conditions, written as JsonLogic in the conditions builder. Integriq MUST test each source record against them. A record that does not meet them MUST be skipped and not written to the target.

#### Scenario: only open cases are copied
- GIVEN a synchronization with the condition `status == "open"` and a source with three open and two closed cases
- WHEN the synchronization runs
- THEN three objects are written and the two closed cases are skipped
- @e2e exclude covered by `tests/Unit/Service/SynchronizationScalarItemCoercionTest.php::testOnlyRecordsMeetingTheConditionsAreWritten` (phpunit); three open of five reach synchronizeContract, created 3, skipped 2

### Requirement: A synchronization runs on its job's schedule (REQ-SCB-012)

A job whose `jobClass` is `SynchronizationAction` MUST run the synchronization named by its `synchronizationId` argument each time the job is due. The job's interval decides when it is due. A disabled job MUST NOT run unless the run is forced. A job without a `synchronizationId` MUST fail with a job log that says so, and run nothing.

#### Scenario: a nightly job copies new records
- GIVEN a synchronization from a source into a register schema
- AND an enabled job with `jobClass` `SynchronizationAction` and that `synchronizationId`
- WHEN the cron pass reaches the job's next run
- THEN the synchronization runs and its new records are written to the register
- AND the job log records the run
- @e2e exclude cron-driven; covered by PHPUnit on JobService and SynchronizationAction

#### Scenario: a disabled job leaves the source alone
- GIVEN the same job with `isEnabled` false
- WHEN the cron pass runs
- THEN the synchronization does not run
- @e2e exclude covered by `tests/Unit/Service/JobServiceExecuteJobTest.php::testADisabledSynchronizationJobDoesNotRun` (phpunit); backend behaviour with no browser surface

#### Scenario: a job without a synchronization says so
- GIVEN a `SynchronizationAction` job without a `synchronizationId` argument
- WHEN the job runs
- THEN the job log reads "No synchronization ID provided" and nothing is synchronised
- @e2e exclude covered by `tests/Unit/Service/Job/SynchronizationActionTest.php::testAJobWithoutASynchronizationIdSaysSoAndRunsNothing` (phpunit); backend behaviour with no browser surface

### Requirement: A push can carry the objects that point at the pushed object (REQ-HRX-003)

A push from a `register/schema` source MUST be able to declare, in `sourceConfig.embedRelated`, objects of another register schema to embed before mapping, each found by filters whose values are read from the pushed object. The engine MUST embed them only after the synchronization's conditions hold, MUST embed nothing for a filter that reads no value instead of querying the whole schema, and MUST refuse the push rather than send a partial list when more objects match than the engine's cap.

#### Scenario: a handoff carries its mutations
- GIVEN a push declaring `mutations` as the `PayrollHandoffMutation` objects whose `handoffId` is the pushed object's `id`
- WHEN a handoff with three such mutations is pushed
- THEN the mapping reads the three mutations under `mutations`
- @e2e exclude covered by `tests/Unit/Service/Synchronization/RelatedObjectEmbedderTest.php::testTheRelatedObjectsAreEmbedded` and `tests/Unit/Service/SynchronizationPayrollExchangeTest.php::testThePushEmbedsTheDeclaredRelations` (phpunit); the declared mutations are embedded under `mutations` before mapping

#### Scenario: a filter reads nothing
- GIVEN a declared relation whose filter path is empty on the pushed object
- WHEN the object is pushed
- THEN the relation is embedded empty and no query is made
- @e2e exclude covered by `tests/Unit/Service/Synchronization/RelatedObjectEmbedderTest.php::testAFilterThatReadsNothingNeverWidensTheQuery` (phpunit); the relation embeds empty and no query is made

### Requirement: A pull can move the object its written objects point at (REQ-HRX-004)

A pull into a register schema MUST be able to declare, in `targetConfig.relatedWriteBack`, a related schema, the property of a written object that holds the related object's id, the state the related object must be in, and the fields to set. The engine MUST apply it once per run, after every write of the run, through a normal save so listeners on the related object run, and MUST NOT apply it in a test run. A related object that cannot be read or saved MUST be logged and MUST NOT fail the run.

#### Scenario: two payslips move their handoff once
- GIVEN a `verzonden` handoff and a pull that writes two payslips naming it
- WHEN the run finishes
- THEN the handoff is saved once with status `ontvangen` and `receivedAt`
- @e2e exclude covered by `tests/Unit/Service/Synchronization/RelatedWriteBackTest.php::testTheHandoffIsMovedOnceAfterTheRun` and `tests/Unit/Service/SynchronizationPayrollExchangeTest.php::testAPullRunMovesTheRelatedObjectOnce` (phpunit); one save, status `ontvangen`, `receivedAt` stamped

### Requirement: A push can deliver a file to an SFTP or FTPS server (REQ-HRX-005)

A push MUST accept the target types `sftp` and `ftps`. The mapped object MUST name the file and hold its rows; the engine MUST write the rows as CSV with a header row into the configured folder on the target source through the remote file client, so the egress guard, the root path, the host key pin and the brokered credential apply. It MUST refuse a file name that carries a path, MUST record the written path as the contract's target id and as `{{ response.path }}` for the write-back, and a delete MUST remove nothing on the server.

#### Scenario: a handoff becomes a file in the bureau's drop
- GIVEN a push with target type `sftp` and path `incoming`
- WHEN a handoff mapped to `812345671L01-2026-09.csv` with three rows is pushed
- THEN `incoming/812345671L01-2026-09.csv` holds a header and three rows, and the handoff's delivery reference is that path
- @e2e exclude covered by `tests/Unit/Service/SynchronizationPayrollExchangeTest.php::testAnSftpTargetDeliversTheFileAndWritesTheOutcomeBack` (phpunit); the CSV (header plus rows) lands at incoming/<name>.csv and the handoff's deliveryReference is that path

### Requirement: A write-back can stamp the time (REQ-HRX-006)

A push's `writeBack` MUST offer `{{ now }}`, the time of the write-back in ISO 8601, beside the outcome placeholders.

#### Scenario: the delivery time is recorded
- GIVEN a push whose write-back sets `deliveredAt` to `{{ now }}`
- WHEN the target accepts the object
- THEN the source object's `deliveredAt` holds the time of the delivery
- @e2e exclude covered by `tests/Unit/Service/SynchronizationPayrollExchangeTest.php::testAnApiPushStampsTheDeliveryTime` (phpunit); backend behaviour with no browser surface

### Requirement: A synchronization can purge a vanished record and its files (REQ-SDP-001)

The disappearance policy MUST accept `purge`. Under `purge`, a target object
whose source record is gone MUST be deleted permanently, including its
files, and MUST keep every guard a delete has: no purge in incremental mode,
on an incomplete fetch, or past the deletion ratio.

#### Scenario: a destroyed Woo document leaves no file behind
@e2e tests/e2e/source-destruction-purge.spec.ts
- GIVEN a publication synchronization with `disappearancePolicy` `purge` and a published document with an attached PDF
- WHEN the source no longer lists the document and a complete full run finishes
- THEN the publication object and its PDF are gone from OpenRegister and from Nextcloud Files, and the run reports one purged object
- e2e: `tests/e2e/source-destruction-purge.spec.ts`

#### Scenario: an incomplete run purges nothing
- GIVEN a `purge` synchronization whose fetch stopped halfway
- WHEN the run finishes
- THEN no object is purged, and the run log gives the incomplete fetch as the reason
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServicePurgeTest.php::testAnIncompleteFetchPurgesNothing` (phpunit); backend behaviour with no browser surface

### Requirement: A destruction notice purges one object without a full run (REQ-SDP-002)

A ZGW notification with `actie` `destroy`, or a signed call to
`POST /api/synchronizations/{id}/destroyed`, MUST resolve the one
synchronization contract whose `originId` names the destroyed record and,
when the synchronization's `onSourceDestroyed` is `purge`, purge that object
at once. Otherwise it MUST apply the synchronization's disappearance policy
to that object. It MUST NOT run a full synchronization and MUST NOT touch an
object without a contract. An unsigned or wrongly signed call MUST be refused
before its body is read. A notice that arrives without a signed-in user MUST
act as the synchronization's owner, with that owner's rights, and MUST act on
nothing when the synchronization has no owner that still exists.

#### Scenario: the DMS destroys a document and the publication follows
@e2e tests/e2e/source-destruction-purge.spec.ts
- GIVEN a publication synchronization with `onSourceDestroyed` `purge` and a ZGW abonnement on the source
- WHEN the source's Notificaties component sends `actie` `destroy` for the document
- THEN the publication made from it is purged with its files within the same request, and no other publication changes
- e2e: `tests/e2e/source-destruction-purge.spec.ts`

#### Scenario: a forged destruction call is refused
- GIVEN a call to the destroyed route with a bad signature
- WHEN it arrives
- THEN it is refused before the body is read, and nothing is deleted
- @e2e exclude covered by `tests/Unit/Controller/SourceDestroyedControllerTest.php::testAForgedCallIsRefusedBeforeTheBodyIsRead` (phpunit); 401, getParams() and applySourceDestruction() are never called

#### Scenario: a signed notice acts as the synchronization's owner
@e2e tests/e2e/source-destruction-purge.spec.ts
- GIVEN a synchronization owned by its administrator, and a signed destruction call with no signed-in user
- WHEN it arrives
- THEN the object is purged with the owner's rights, and with no owner left the call is answered 403 and nothing is deleted
- e2e: `tests/e2e/source-destruction-purge.spec.ts` (the notice is posted with no signed-in user and purges); the no-owner refusal is covered by PHPUnit on SourceDestructionService and the controller

### Requirement: Every purge is recorded and a refused purge stays visible (REQ-SDP-003)

Each purge MUST write a contract log entry naming the synchronization, the
source record, the purged object and the trigger, and MUST keep the contract
with `targetLastAction` `purge`. When OpenRegister refuses the permanent
delete, the engine MUST record the refusal and leave the object as it was,
and MUST NOT fall back to a soft delete.

#### Scenario: an auditor finds what was purged
@e2e tests/e2e/source-destruction-purge.spec.ts
- GIVEN a purge on a destruction notice last week
- WHEN an administrator opens the synchronization's contract logs
- THEN the entry shows the source record, the purged object id, the notice and the time
- e2e: `tests/e2e/source-destruction-purge.spec.ts`

#### Scenario: a restricted object is not quietly soft deleted
- GIVEN a publication another object restricts
- WHEN a purge is attempted
- THEN the publication stays with its files, and the run lists the refusal with OpenRegister's reason
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServicePurgeTest.php::testARefusedPurgeLeavesTheObjectAndIsListed` (phpunit); OpenRegister's referential-integrity refusal leaves the object undeleted (no soft or permanent delete), the run lists the refusal with OpenRegister's reason, and the contract log records purge_refused

### Requirement: Run on a register/schema synchronization pushes the ready objects (REQ-RSR-001)

Running a `register/schema` synchronization without an object SHALL send every object of
that register and schema through the intern-to-extern path a save uses, under one run log.
An object whose conditions do not hold SHALL be skipped, never withdrawn.

#### Scenario: an object saved before the synchronization existed goes out on Run

- **GIVEN** a `register/schema` synchronization whose conditions require `deliveryStatus = ready_for_writeback`
- **AND** an object in that state saved before the synchronization was created
- **WHEN** the synchronization is run
- **THEN** the object SHALL be pushed to the target
- **AND** the run log SHALL count it as pushed
- @e2e exclude covered by `tests/Unit/Service/SynchronizationRegisterRunTest.php::testReadyObjectsArePushedAndDeliveredOnesAreLeftAlone` (phpunit); a full Run reads every object of register 12 / schema 34; d-1, ready_for_writeback with no contract (saved before the synchronization existed), goes through intern-to-extern once as a push (not a delete) and the run log counts it updated 1 of found 2

#### Scenario: a delivered object is left alone

- **GIVEN** the same synchronization with `targetConfig.deleteWhenConditionsFail: true`
- **AND** an object in `written_back` whose contract names a target id
- **WHEN** the synchronization is run
- **THEN** the object SHALL be skipped
- **AND** nothing SHALL be deleted at the target
- @e2e exclude covered by `tests/Unit/Service/SynchronizationRegisterRunTest.php::testReadyObjectsArePushedAndDeliveredOnesAreLeftAlone` (phpunit); backend behaviour with no browser surface

### Requirement: One full run of a synchronization at a time, and a failed run is recorded (REQ-027)

Two runs of one synchronization SHALL NOT write the same object twice, and a run
that fails SHALL say why:

- **One run at a time.** A full run SHALL hold an exclusive lock per
  synchronization; an overlapping run SHALL be refused with `already_running`
  and write nothing. Test runs and single-object runs take no lock.
- **Contracts are read across tenants.** Contract lookups SHALL NOT be filtered
  by multitenancy, so an existing contract is always found, whoever started the run.
- **A failed run is recorded.** A run that throws SHALL save its run log with the
  exception class, message and place, finish its progress record and trace as
  `failed`, and release its lock.

#### Scenario: an overlapping run is refused

- **GIVEN** a full run of a synchronization is in progress
- **WHEN** a second full run of the same synchronization starts
- **THEN** it returns `already_running` and writes nothing
- **AND** the cron action reports it as a skip, not a failure
- @e2e exclude covered by `tests/Unit/Service/SynchronizationRunLockTest.php::testAnOverlappingRunIsRefused` (phpunit); backend behaviour with no browser surface

#### Scenario: a failed run is visible

- **GIVEN** a run throws outside per-item isolation
- **THEN** a run log is saved with the exception class, message and place
- **AND** the run progress and trace are finished as `failed`
- **AND** the run lock is released
- @e2e exclude covered by `tests/Unit/Service/SynchronizationRunLockTest.php::testAFailedRunLeavesARunLogAndReleasesItsLock` (phpunit); backend behaviour with no browser surface

#### Scenario: a cron run finds the contracts a manual run wrote

- **GIVEN** a manual run in an organisation wrote contracts
- **WHEN** a cron run with no active organisation runs the same synchronization
- **THEN** it finds those contracts and does not write their objects again
- @e2e exclude covered by `tests/Unit/Service/SynchronizationContractFirstTest.php::testACronRunFindsTheContractsAManualRunWrote` (phpunit); contracts written under an organisation are matched by a run with no active organisation, which skips both objects without a new claim or a second write

### Requirement: A synchronization runs one way (#2172)

A synchronization SHALL carry no reverse (target-to-source) mapping. Sending
changes made in a register back to its source SHALL be a flow, not a field of the
synchronization (Ruben, 8 Dec 2026). The schema SHALL NOT declare
`targetSourceMapping`, the editor SHALL NOT offer it, an export SHALL leave a
stored value out and an import SHALL drop it.

#### Scenario: an older export imports without its reverse mapping

- **GIVEN** an exported synchronization that carries `targetSourceMapping`
- **WHEN** it is imported
- **THEN** the imported synchronization has no `targetSourceMapping`
- **AND** its `sourceTargetMapping` is resolved as before
- @e2e exclude covered by `tests/Unit/Service/ConfigurationHandlers/SynchronizationHandlerGoldenTest.php::testEveryCaseMatchesTheGoldenFile` (phpunit); case mapping-slugs imports {sourceTargetMapping: 7} with targetSourceMapping dropped (tests/fixtures/configuration/synchronization-handler.json)

#### Scenario: the editor offers one mapping direction

@e2e tests/e2e/sync-editor-mapping-direction.spec.ts
- **GIVEN** an admin edits a synchronization
- **THEN** the mapping tab offers the source-to-target mapping and the hash mapping
- **AND** no target-to-source mapping

### Requirement: A synchronization's conditions become a drop gate on the generated flow

When `occ integriq:synchronization-to-flow` generates a flow from a
synchronization that declares `conditions`, the generator SHALL put them on
the first per-item step after `explode` (the `map` step, or `contract` when
there is no mapping) as OpenRegister's step-level `condition` with
`conditionMode: "drop"` (integriq#1969, openregister#14528), instead of
refusing the synchronization. This mirrors the legacy engine: an item whose
conditions fail is screened out before mapping and contract, earns no target
id, and is therefore swept like an item the source no longer returns. Every
`var` path SHALL be read from the source object on the item
(`json.source.<path>`), a list of conditions SHALL all have to hold, and each
SHALL keep the item unless it is strictly `false`, as the legacy engine does.

The generator SHALL still refuse, by name, conditions it cannot carry: a path
into the legacy flow token or a key with an encoded dot, an operator that
rebinds `var` (`map`, `filter`, `reduce`, `all`, `some`, `none`), a value that
is not an expression or a list of them, `sourceConfig.fetchExtraDataBeforeConditions`
(no generated step fetches that data), and an OpenRegister that does not yet
apply step conditions (the gate would be ignored). Source: integriq#1968.

#### Scenario: Conditions gate the map step

- **GIVEN** a migratable synchronization with a mapping and `conditions`
  `[{"==": [{"var": "status"}, "open"]}]`
- **WHEN** a flow is generated from it
- **THEN** it is not refused
- **AND** the `map` step carries `conditionMode: "drop"` and a `condition`
  reading `json.source.status`
- @e2e exclude covered by `tests/Unit/Service/SynchronizationFlowGeneratorTest.php::testConditionsBecomeADropGateOnTheFirstPerItemStep` (phpunit); no refusals, map step conditionMode drop, condition reads json.source.status

#### Scenario: Conditions the gate cannot carry are refused by name

- **GIVEN** a synchronization whose conditions read `flowToken.user`
- **WHEN** a flow is generated from it
- **THEN** generation is refused with a reason naming `"flowToken.user"`

@e2e exclude migration command with no screen of its own; asserted by phpunit:SynchronizationFlowGeneratorTest

### Requirement: A generated flow fetches exactly what the synchronization fetches

The `source-paginate` step of a generated flow SHALL fetch through the legacy
`getAllObjectsFromApi()` with the whole synchronization record, so every fetch
and pagination field it reads (`endpoint`, `query`, `headers`, `body`,
`paginationIn`, `paginationMode`, `paginationQuery`, `paginationFirstPage`,
`resultsPosition`, `totalPosition`, `usesPagination`, `format`,
`prefetchConcurrency`, `maxMemoryPercent`) applies unchanged (audited for
#1968: each is read only on paths reachable from that method). A source with
`resultsPosition: "_object"` answers with one object, and the step SHALL yield
that object as one item, as the legacy run wraps it, never its fields as
separate objects.

Fields read outside the fetch SHALL be refused by name when the generated
flow does not apply them: a message schema in `sourceConfig.validation` or
`targetConfig.validation` (REQ-MSV-003, which in mode refuse stops items).
`formId`/`viewId` (other source types), `cursorField` (incremental mode) and
`subObjects` are refused with their source type, sync mode or name; `logs` and
`maxEmbeddedContracts` shape the legacy run log, which a flow run replaces
with its own.

#### Scenario: A single-object source yields one item

- **GIVEN** a synchronization with `resultsPosition: "_object"` whose source
  answers `{"id": "only", "name": "The one object"}`
- **WHEN** the generated flow's fetch step runs
- **THEN** the page's results are that one object
- @e2e exclude covered by `tests/Unit/Flow/SourcePaginateNodeTest.php::testASingleObjectSourceYieldsTheObjectNotItsFields` (phpunit); backend behaviour with no browser surface

#### Scenario: A message schema is refused

- **GIVEN** a synchronization with `sourceConfig.validation.messageSchema`
- **WHEN** a flow is generated from it
- **THEN** generation is refused with a reason naming `sourceConfig.validation`

@e2e exclude migration command with no screen of its own; asserted by phpunit:SourcePaginateNodeTest and SynchronizationFlowGeneratorTest

### Requirement: Embedded origin references are resolved to target ids in a generated flow

A flow step `openconnector.resolve-references` SHALL rewrite the origin ids
embedded in the object at its `position` into the target ids their
synchronization contracts record, through the legacy
`replaceRelatedOriginIds()` walk: `references` is shaped like the object, a
field whose value is `"true"` has its id (or the uuid inside its URL)
replaced, an object descends one level (a list of objects included), and
`replaceId: true` also replaces the object's own `id` from its `originId`. An
item without an object at `position` passes unchanged; a failed lookup follows
the step's `onError`.

When `occ integriq:synchronization-to-flow` generates a flow from a
synchronization with `sourceConfig.idsToReplaceWithTargetIdsBeforeRules`
and/or `sourceConfig.originIdsToReplace`, it SHALL emit those steps on the
written object between `target-uuid` and `write`, in the legacy order (the
first with `replaceId: true`, then the second), instead of refusing. Only a
shape the step cannot read stays refused: a list, or dotted top-level keys.
Source: integriq#1968.

#### Scenario: Both rewrites become steps before the write

- **GIVEN** a synchronization with `idsToReplaceWithTargetIdsBeforeRules`
  `{"parent": "true"}` and `originIdsToReplace` `{"documents": {"url": "true"}}`
- **WHEN** a flow is generated from it
- **THEN** it is not refused, and the steps after `target-uuid` are
  `references-before-rules` (`replaceId: true`), `references`, then `write`

@e2e exclude migration command with no screen of its own; asserted by phpunit:ResolveReferencesNodeTest and SynchronizationFlowGeneratorTest

### Requirement: The target extend fetch flag reads as a boolean (REQ-029)

A push's `targetConfig.extend_input_fetch_object` MUST be read the way
`sourceConfig.extendInputFetchObjectBeforeConditions` is, with PHP's
`FILTER_VALIDATE_BOOLEAN`: `true`, `1`, `'1'`, `'true'`, `'yes'` and `'on'`
fetch the object again with the `extend_input` properties extended; `false`,
`0`, `'0'`, `'false'`, `'no'`, `null`, `''` and any other value only extend the
object as it is. A loose comparison that lets `false` or `0` fetch is not allowed.
Source: cov-unit-1 note (7 Dec 2026).

#### Scenario: false does not fetch

- **GIVEN** a target config `{"extend_input": ["zaak"], "extend_input_fetch_object": false}`
- **WHEN** an object is pushed
- **THEN** the object is extended without being fetched again
- @e2e exclude covered by `tests/Unit/Service/SynchronizationInternToExternTest.php::testEveryCaseMatchesTheGoldenFile` (phpunit); case target-extend-fetch-false extends zaak (mapper.find) with no openRegisters.find of the object, unlike target-extend-fetch-true

#### Scenario: the string true fetches

- **GIVEN** a target config `{"extend_input": ["zaak"], "extend_input_fetch_object": "true"}`
- **WHEN** an object is pushed
- **THEN** the object is fetched again with `zaak` extended

@e2e exclude engine configuration flag with no screen of its own; asserted by phpunit:SynchronizationInternToExternTest (golden cases target-extend-fetch-*) and SynchronizationBatchGuardsCoverageTest

<!-- Merged from connectors-inavigator-case-types (archived 2026-12-26). -->

### Requirement: A gated run stores its change set on the approval request (REQ-INAV-003)

When a run pauses at the approval gate of REQ-015, the engine MUST store on
the `approval_request` a change set listing, per object, whether it would be
created, changed with the fields that differ before and after, or removed,
plus a count of unchanged objects and a fingerprint of the set. Removals
MUST only be listed when REQ-010 would allow a deletion in that run. A run
MUST NOT write any target object while it builds the change set.

#### Scenario: an administrator sees what a case type re-import would change
- GIVEN a gated case type synchronization and a source where one case type gained a status type and one was withdrawn
- WHEN the run pauses for approval
- THEN the approval screen lists one changed case type with the added status type, one removed case type, and the number unchanged
- e2e: `tests/e2e/inavigator-case-types.spec.ts`

#### Scenario: an incomplete fetch lists no removals
- GIVEN a gated run whose fetch was incomplete
- WHEN the change set is built
- THEN it lists no removed objects, because REQ-010 forbids deletion in that run
- @e2e exclude an engine branch with no screen of its own; covered by PHPUnit on SynchronizationService

### Requirement: Accepting writes the previewed change set or asks again (REQ-INAV-004)

When an approved request resumes the run, the engine MUST rebuild the
change set and compare its fingerprint with the stored one. When they match,
the engine MUST write. When they differ, it MUST write nothing, record the
request as superseded, and open a new request with the new change set.

#### Scenario: the source changed after the preview
- GIVEN an approval request whose source changed between preview and accept
- WHEN the approver accepts
- THEN no case type is written, the request shows superseded, and a new request shows the new changes
- @e2e exclude covered by `tests/Unit/Service/SynchronizationServiceApprovalGateTest.php::testAnAcceptAfterTheSourceChangedWritesNothingAndAsksAgain` (phpunit); an accept whose previewed fingerprint no longer matches never calls updateTarget (0 created), marks the accepted request superseded by the new one, opens one new pending approval request for the current change set, and answers approval_superseded
- e2e: `tests/e2e/inavigator-case-types.spec.ts`

#### Scenario: an unchanged source is written as previewed
- GIVEN an approval request whose source did not change
- WHEN the approver accepts
- THEN exactly the previewed creates, changes and removals are written
