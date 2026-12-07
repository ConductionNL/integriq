# Tasks: retire-integriq-flow-schema

Before starting: `integriq-flow-nodes` must be landed, not merely proposed.
This change consumes `openconnector.source-call` and
`openconnector.synchronization-run`; without them the migrated flows have no
node for their two most common steps and every migrated flow is dead on
arrival.

## Pre-implementation Gate

- [x] PO sign-off on the editor change: users lose Integriq's step-list editor and gain OpenRegister's visual flow builder. This is a UX decision, and taking it after the migration is taking it too late.
  > Decided 29 Nov 2026 (coordinator, delegated by Ruben; FINISH-ORDER DECISIONS, option (a)): OpenRegister's flow builder is the only flow editor; integriq's Flows page lists and opens flows in it (it already does: the manifest's `Flows` index reads the `flows` entity source and `FlowDetail` is the shared `flow` page type). Tasks 3-4 proceed. Dropping the `flow` schema itself is NOT done by a lane: it is a runbook step (no schema prune by a lane), and the schema stays registered and unused.
- [x] Confirm whether OpenRegister has an event-EMIT node. The `event` step type has no confirmed counterpart; if none exists this change grows by one contributed node.
  > Confirmed 2026-09-02 against openregister origin/development `lib/Service/Flow/Nodes/`: no CloudEvent emitter exists (the send-* nodes address people — email, notification, Talk — not systems). The change therefore grew by `openconnector.event-emit`, contributed below.
- [x] Count the live `flow` objects per instance. A migration whose blast radius is unmeasured is a migration whose rollback is unplanned.
  > Measured 2026-09-02 on the dev instance (postgres, `oc_openregister_objects` + `oc_openregister_table_1_1`): ONE schema row carries slug `flow` (id 1) and it holds ZERO live objects. The migration is a no-op there; other instances measure themselves with the dry run `occ integriq:flow:steps-to-graph`, which reports one row per flow before anything is written.

## Implementation Tasks

### 1. The missing node

- [x] Contribute `openconnector.approval-request` via `RegisterFlowNodesEvent`, implementing `IFlowNode`
- [x] Pause/resume rides on `AwaitSignalNode`; the node emits the signal name the approval resolves to
- [x] Unit tests: an approved request resumes the flow, a rejected one takes the reject edge, an expired one fails closed
- [x] Contribute the event-emit node if the gate above found none

### 2. The step-to-graph migration

- [x] A pure, tested translator: `steps[]` to `nodes`/`edges`. Step `order` becomes the node id, so `branch` targets stay valid without renumbering
- [x] Property tests: a flow with duplicate `order` values is rejected exactly as `FlowRunnerService::run()` rejects it today, rather than silently producing a graph with a lost node
- [x] A repair step that rewrites live `flow` objects in place, idempotent, refusing rather than overwriting when an object already carries `nodes`
  > Delivered 2026-09-02 as `FlowStepsToGraphTranslator` (pure) + `FlowGraphMigrationService` (live objects) + repair step `MigrateFlowStepsToGraph` + occ command `integriq:flow:steps-to-graph` (dry run by default, `--apply` writes, `--rollback --apply` removes the graph again; `steps` is kept through both directions as the rollback shape). The engine-side wiring also landed: `ApprovalService::suspendForEngineRun()`, `EngineSignalService` (guarded `FlowRunSignalService::signalAs` delivery) and the `engineRunUuid`/`signalNodeId`/`question` approval_request schema extension. Tasks 3-5 below stay open on purpose: retiring the runner and the schema only starts once migrated flows have run in anger on the engine.

  > 2026-11-29 live (sandbox Nextcloud 34.0.6 + MariaDB, OpenRegister main abdb1d7d): two defects in the translator's output, found by running it on OpenRegister's engine. (1) Node ids were the bare order ("10"), which OpenRegister's node map turns into integer keys, so every run failed with a TypeError in `FlowDefinitionBuilder` before its first step. Step order 10 is now node `step-10`, which keeps branch targets valid without renumbering. (2) A branch step's conditions rode on its edges, which the engine does not read, so every branch fired. The switch now declares them as `exits` (`branch-<index>`, then `default` as the else) and each edge names its exit with `fromExit`, the shape `RuleToFlowGenerator` already writes. A translated branch flow took exactly one branch both ways live. A flow migrated before this fix keeps the old shape (the repair step skips objects that already carry `nodes`): `--rollback --apply` then `--apply` rewrites it. Still open for task 3: the legacy conditions read FlowToken slots (`syncOutputAmended`, `requestAmended`, ...), which the engine's expression document (`json`, `context`, ...) does not carry, so a migrated condition evaluates false and takes the else.

- [x] Branch conditions are rewritten from the FlowToken slots onto the engine's item for the step whose result reaches the branch (`FlowTokenConditionTranslator`, `FlowBranchFeeds`), and a condition with no counterpart refuses the flow with the path named
  > 2026-11-29, the open point of the live note above: after a mapping (or before any step) both result slots read `json`; after a call they read `json.response` with `statusCode` as `status`. `requestOriginal`/`requestAmended`, synchronization and event results, a result that differs between the paths into the branch, `syncOutputAmended` before any step, and paths inside `map`/`filter`/`reduce`/`all`/`some`/`none`/`missing`/`missing_some` are refused by name. A path neither document has stays verbatim. PHPUnit: `FlowTokenConditionTranslatorTest` (including the same condition evaluated by JsonLogic on the runner's token and on the engine's item), `FlowBranchFeedsTest`, `FlowStepsToGraphTranslatorTest`. A flow migrated before this keeps its old conditions: `--rollback --apply` then `--apply` rewrites it.

### 3. Retire the runner

- [x] `FlowsController` reads through the openregister register rather than `integriq`
  > 2026-11-30: `POST /api/flows/{id}/run` resolves the id through OpenRegister's `FlowService` (new `EngineFlowRunner`, referenced by name like `EngineSignalService`) and runs it inline as the manual trigger, so the engine's owner check and published-version rule apply; its refusals keep their status (403 not runnable by the caller, 409 unpublished or dead end, 422 unattributed) and a run that ended failed, stopped or dead-lettered answers 500. An id the engine does not know falls back to `FlowRunnerService` inside the runner, until the item below retires it; the controller depends on the runner alone. PHPUnit: `EngineFlowRunnerTest`, `FlowsControllerTest`.
- [x] `FlowRunnerService` deleted; its callers moved to OpenRegister's `FlowRunService`
  > 2026-11-30, in progress: the Flows page's Run (3.1) and the cron `FlowAction` now run through `EngineFlowRunner` (OpenRegister's `FlowService`, as the session user; a job runs as its `userId`, and a job without one is refused by the engine, ADR-099, logged as the job's ERROR). Still on `FlowRunnerService`: the event action kind `flow` (`EventService`), the endpoint rule type `flow` (`EndpointService`) and approval resume/stop of legacy suspensions (`ApprovalDecisionService`); the service is deleted once those move.
  > 2026-11-30, the identity decision (coordinator, delegated by Ruben, option (b)): the endpoint rule type `flow` (`EndpointService::processFlowRule`) runs through `EngineFlowRunner::run()` as the session user, which the endpoint's authentication has made the authenticated consumer's account; an unauthenticated call has none and the engine refuses, a rule failure carrying the engine's reason. The event action kind `flow` (`EventService::dispatchFlowAction`) runs through the new `EngineFlowRunner::runAsUser()` as the subscription's `action.runAs` (new `event_subscription` property, schema 1.6.0), with the event payload as the run's subject; no `runAs`, or a uid nobody has, is refused (422, the delivery failure and dead-letter reason) before the engine is asked. No system context anywhere. `EventsController` refuses `action.runAs` from a non-admin on create and update (403). PHPUnit: `EngineFlowRunnerTest`, `EventServiceTest`, `EventServiceActionDispatchGoldenTest`, `EndpointServiceTest`, `EventsControllerRunAsGateTest`. Still on `FlowRunnerService`: approval resume/stop of legacy suspensions (`ApprovalDecisionService`) and `EngineFlowRunner`'s fallback for an id the engine lacks; both are legacy `flow` objects only, so the service goes with the schema runbook (task 4).
  > 2026-12-05 (or-03, overflow): done. The last callers moved: approval of a suspension the old runner made (`flowRunId`) is refused with 410 and leaves the request pending (that run cannot resume); rejecting it still stops the old `flow_run` through the new `RetiredFlowRunCloser` (REQ-005 for the leftovers). `EngineFlowRunner` lost its legacy fallback: an id the engine lacks answers 404, an OpenRegister without the engine 503. `FlowRunnerService`, its interface, `Helper/FlowExecution`, `FlowRunException`, `ApprovalService::suspendForFlow()` and their tests are deleted. The two flow pickers (endpoint rule `FlowForm`, event subscription) now list OpenRegister's flows from `GET /api/flows` by uuid, the id the engine runs; they listed integriq `flow` objects, which only the old runner could run. PHPUnit `EngineFlowRunnerTest`, `ApprovalDecisionServiceGoldenTest`, `ApprovalsControllerTest`; vitest `endpointFlowRule`, `subscriptionFlowAction`.
- [x] `RuleToFlowGenerator` emits `nodes`/`edges`; its `TYPE_FLOW` constant follows
  > 2026-11-30: already true on development, built under flow-native-synchronization 3.3: the generator renders a rule as an OpenRegister flow document (`openregister.trigger-object`, an `openregister.switch` with `exits`, the action step, `openregister.end`), never a step list. `TYPE_FLOW` follows OpenRegister's engine: a `flow` rule becomes an `openregister.sub-flow` node on the rule's `configuration.flow`, which is an OpenRegister flow id now that OpenRegister's builder is the only editor. PHPUnit: `RuleToFlowGeneratorTest` (the sub-flow step case and the refusal of a flow rule without `configuration.flow`).
- [x] `FlowRunnerService::SCHEMA_FLOW`, `SCHEMA_FLOW_RUN` and `SCHEMA_FLOW_RUN_LOG` removed with it
  > 2026-12-05 (or-03, overflow): removed with the class. The two readers of the retired schemas keep their own private slugs: `FlowGraphMigrationService` (`flow`, which stays registered and unused until the task 4 runbook) and `RetiredFlowRunCloser` (`flow_run`, kept readable per 4.2).

### 4. Retire the schemas

> 2026-11-30, per the 29 Nov decision (option (a)): dropping the `flow` schema is NOT done by a lane. It is a runbook step for the instances (no schema prune by a lane), and until then the schema stays registered and unused. The items below therefore stay open for that runbook; the lane builds task 3 only.

- [x] Remove `flow` from `register.d/visual-flow-orchestration.json` and from the register's schema list
  > 2026-12-07 (integriq-p1, per TASK-TRIAGE 7 Dec: the descriptor edit is lane work, the prune stays the instance runbook): the `flow` schema body and its entry in the register's schema list are gone; `flow_run.flowId` lost its `$ref` to it (now a plain id kept as history, flow_run 1.0.1); the three `flow` demo objects left `integriq_mock_register.json` (demo 1.0.6); `flow` left the authorization ratchet's KNOWN_OPEN list. `FlowGraphMigrationService` already treats a missing schema as no flows to migrate. PHPUnit unit suite 11754 green.
- [x] Keep `flow_run` and `flow_run_log`, retired but present, so run history stays readable. Record that decision in the fragment's `$comment`
  > 2026-12-07: recorded in the fragment's `$comment` (also why: `RetiredFlowRunCloser` still stops a legacy run).
- [x] Bump `info.version`, or the descriptor change never reaches an existing install
  > 2026-12-07: `integriq_register.json` info.version 1.2.3 -> 1.2.4.
- [x] `occ openregister:schemas:prune-retired --app integriq --slug flow --apply` on each instance, because the import unions schema ids and never removes one
  - 7 Dec 2026, laptop demo host (localhost-1; Ruben's 7 Dec decision: the laptop counts as the demo host; NC 34.0.0 + PostgreSQL 16, OpenRegister main 9b45fde8, integriq development 3d535c8, zuiddrecht example set): 'flow (id=604, app=integriq): 0 object(s), referenced by 1 register(s); unlinked from register id=37 (integriq); DELETED (objects removed=0, table dropped=yes); Pruned=1'. Then `occ maintenance:repair` reimported the register (exit 0).
- [x] Regenerate `contracts/fleet-schema-slugs.json` in hydra-gates so gate-106's baseline stops recording `flow` as shared
  > 2026-12-07: ConductionNL/.github hydra-gates, `flow` now lists openregister only (scoped edit; a full integriq rescan would also take in ~45 newer integriq slugs, a separate review). gate-106 on the changed fragment: 0 findings; its tests 11/11.

### 5. Prove it

- [x] E2E: a flow that calls a Source, maps the response and writes an object runs green end to end on OpenRegister's engine
- [x] E2E: an approval step pauses the run and resumes on approve
  > Both E2E specs are written in `tests/e2e/spec-coverage/flow-engine-retirement.spec.ts` (occ/worker driving in `tests/e2e/support/flowWorker.ts`). Left unticked until they have run green against a live instance.
  > 2026-11-29 live (sandbox Nextcloud 34.0.6 + MariaDB, OpenRegister main abdb1d7d, integriq development 37e5f145): 2 passed, twice. The first run found a spec red, not an engine one: the approval flow put its branch conditions on the edges, which OpenRegister's engine does not read (conditions belong on the branching node's `exits`, edges name one with `fromExit`), so a rejected run reached both end nodes and stopped on `approved`. The switch now declares an `approved` exit guarded on the decision and `rejected` as the else, and the test also checks the rejection is what the switch received.
- [x] The migration repair step runs twice with the same result
  > Proven at the service the repair step calls: `FlowGraphMigrationServiceTest::testMigratingTwiceGivesTheSameResult` runs `migrate(apply: true)` twice over one stateful store; the second run writes nothing and the stored graph is unchanged.
- [x] `occ openregister:schemas:prune-retired --app integriq --slug flow` reports not-found afterwards, which is the proof the row is gone rather than the descriptor merely edited
  - 7 Dec 2026, laptop demo host (localhost-1; Ruben's 7 Dec decision: the laptop counts as the demo host; NC 34.0.0 + PostgreSQL 16, OpenRegister main 9b45fde8, integriq development 3d535c8, zuiddrecht example set): after the prune and a reimport: 'SKIP "flow": app "integriq" owns no schema with that slug; Pruned=0, skipped=0, not-found=1'.
