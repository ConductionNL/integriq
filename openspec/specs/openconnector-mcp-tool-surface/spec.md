# openconnector-mcp-tool-surface Specification

## Purpose
TBD - created by archiving change openconnector-mcp-adoption. Update Purpose after archive.
## Requirements
### Requirement: REQ-MCP-101 — Integriq's MCP tool surface MUST be declared on the schema via the `x-openregister-mcp` dialect and MUST NOT be hand-written in PHP, except for curated action tools

Integriq MUST NOT ship an MCP tool provider or an `IMcpToolProvider` implementation
(ADR-063); every **read over a schema** MUST remain derived by OpenRegister from the per-schema
`configuration["x-openregister-mcp"]` block, producing `integriq.{schema}.{verb}` ids, and a
schema without the dialect MUST produce no derived tools. Integriq MAY ship curated
`#[McpTool]`-annotated methods on `lib/Mcp/IntegriqAgentTools.php`, discovered through
`lib/Mcp/IntegriqScannableServices.php` registered under
`OCA\OpenRegister\Mcp\IMcpScannableServices::integriq`, and MUST do so only for the action
tools and the payload-free read enumerated in REQ-MCP-105. Every curated tool id MUST be
2-segment (`integriq.{toolName}`) so it can never shadow a derived 3-segment id.

#### Scenario: the read surface is still schema-declared, not coded
- **WHEN** the tool list is enumerated
- **THEN** every `integriq.{schema}.{verb}` tool comes from the register dialect
- **AND** `lib/Mcp/` contains no `IMcpToolProvider` implementation and no derived-read reimplementation
- @e2e exclude covered by `tests/Unit/Mcp/McpToolSurfaceDeclarationTest.php::testTheReadSurfaceIsSixteenDeclaredReadsAndNothingCoded` (phpunit); the tool surface is read by an agent over MCP, not by a browser

#### Scenario: curated action tools are discovered, not registered as a provider
- **GIVEN** the app is installed and enabled
- **WHEN** the container is asked for `IMcpToolProvider::integriq`
- **THEN** no service exists under that alias
- **AND** `IMcpScannableServices::integriq` resolves to `IntegriqScannableServices` returning `[IntegriqAgentTools::class]`
- @e2e exclude covered by `tests/Unit/AppInfo/AreaRegistrarsTest.php::testTheAgentToolsAreDiscoveredNotRegisteredAsAProvider` (phpunit); the scannable alias resolves to IntegriqScannableServices returning [IntegriqAgentTools::class], and no registrar or lib/ file binds IMcpToolProvider::integriq

### Requirement: REQ-MCP-102 — Exactly 8 operational schemas MUST be exposed, read-only, and every declared `search` filter MUST be a real property of its schema

Exactly **8** of integriq's 27 schemas MUST carry the dialect: `endpoint`, `mapping`,
`synchronization`, `synchronization_contract`, `call_log`, `job`, `job_log`,
`synchronization_log`. Each MUST declare `enabled: true` and a `tools` map containing **only**
`search` and `get`. Each verb MUST carry agent-facing `description` prose that states what the
tool returns and when to reach for it, plus `scope: "read"` and `readOnlyHint: true`. Each
`search` MUST declare a `filters` list in which **every entry is a real property of that
schema** — OpenRegister's `McpAnnotationValidator` rejects an unknown filter and a single bad
filter fails the whole register import. The exposed set MUST be limited to **operational triage**
(what is configured, what ran, what failed); no schema may be added without an explicit spec
change that argues against the exclusion rationale in `design.md`.

#### Scenario: the derived surface is 16 read tools and nothing else
- **GIVEN** OpenRegister's derived-tool engine is deployed
- **WHEN** the MCP tool list is enumerated
- **THEN** exactly 16 integriq tools exist (8 schemas x `search` + `get`)
- **AND** every one of them is `readOnlyHint: true` and `scope: "read"`
- @e2e exclude covered by `tests/Unit/Mcp/McpToolSurfaceDeclarationTest.php::testTheReadSurfaceIsSixteenDeclaredReadsAndNothingCoded` (phpunit); the tool surface is read by an agent over MCP, not by a browser

#### Scenario: an unknown search filter fails the import rather than shipping
- **GIVEN** a `search.filters` entry that is not a property of its schema
- **WHEN** the register is imported
- **THEN** `McpAnnotationValidator` rejects the schema and the import fails loudly
- @e2e exclude the MCP tool surface is consumed by an AI agent over the MCP protocol, not by a browser. The scenarios assert which tools are DERIVED from the schema declarations, which is a property of the derivation and not of any rendered page

### Requirement: REQ-MCP-103 — Integriq MUST NOT expose any MCP object-write verb on any schema, because its objects are the integration control plane; action execution is admitted only under approval and attribution

No `create`, `update`, or `delete` verb MUST be declared on any integriq schema, and no
curated tool MUST create, update, or delete a `source`, `endpoint`, `mapping`, `rule`,
`consumer`, `event_subscription`, `synchronization`, `synchronization_contract`, `job`, or any
log object — including toggling `job.isEnabled`, which is a persistent control-plane mutation
with no controller action and is explicitly refused. The takeover-chain rationale stands: writing
configuration redirects, opens, alters, or destroys data flows, and ingested upstream data reaches
the agent's context. What this requirement now admits is **execution of existing configuration**
through curated action tools (REQ-MCP-105), and only because both re-enabling conditions are met
mechanically: a server-verified human approval on every effectful path (REQ-MCP-107) and
agent-principal attribution in the audit trail (REQ-MCP-108).

#### Scenario: no integriq object-write tool is derivable or curated
- **WHEN** the MCP tool list is enumerated
- **THEN** no `integriq.*.create`, `integriq.*.update`, or `integriq.*.delete` tool exists
- **AND** no curated tool accepts an argument that names a schema property to write
- @e2e exclude covered by `tests/Unit/Mcp/McpToolSurfaceDeclarationTest.php::testNoObjectWriteToolIsDerivableOrCurated` (phpunit); the tool surface is read by an agent over MCP, not by a browser

#### Scenario: an agent still cannot redirect, create, toggle, or destroy a data flow
- **GIVEN** an agent instructed (or prompt-injected via ingested upstream data) to repoint a source, add an endpoint, disable a job, or delete a mapping
- **WHEN** it searches the tool registry
- **THEN** no tool exists for any of those acts, and none of the action tools can be bent to them (they accept object ids to *execute*, never property values to *store*)
- @e2e exclude covered by `tests/Unit/Mcp/McpToolSurfaceDeclarationTest.php::testNoToolRedirectsCreatesTogglesOrDestroysADataFlow` and `tests/Unit/Mcp/IntegriqAgentToolsTest.php::testAToolTakesIdsNeverContent` (phpunit); the tool surface is read by an agent over MCP, not by a browser

### Requirement: REQ-MCP-104 — Credential-bearing schemas MUST be excluded from the tool surface entirely, including `get`, because controller-side redaction does not protect a derived tool

A schema that stores live credential material in the persisted object MUST NOT carry the
`x-openregister-mcp` dialect at all — not even a read verb. This MUST apply to `source`
(`password`, `apikey`, `secret`, `jwt`, `authenticationConfig` — all plaintext per local
ADR-007), `consumer` (`authorizationConfiguration`, plaintext), `event_subscription`
(`protocolSettings.signingSecret`), `rule` (an `authorization`-typed rule's `configuration`
carries the injected header value), `lti_platform` and `lti_tool` (`signingKeys`), and the three
`eudi_*` schemas (`callbackSigningSecret`, `accessTokenHash`, `currentToken`). The reason is
structural: integriq's secret masking is implemented in its **controllers** (e.g.
`EventsController::redactSubscription()`), and an OpenRegister-derived MCP tool reads the stored
object **without passing through any integriq controller** — so controller-side redaction
offers no protection whatsoever against an MCP `get`. Redaction performed at **write** time (as
`CallService::buildResponseData()` does for `call_log`, scrubbing Authorization headers,
basic-auth, query-string secrets and echoed secret values before persisting) DOES protect the
stored object, and a schema so protected MAY be exposed read-only.

#### Scenario: no tool exists for any credential-bearing schema
- **WHEN** the MCP tool list is enumerated
- **THEN** no `integriq.source.*`, `integriq.consumer.*`, `integriq.rule.*`, `integriq.event_subscription.*`, `integriq.lti_platform.*`, `integriq.lti_tool.*`, or `integriq.eudi_*.*` tool exists
- **AND** no plaintext password, API key, OAuth secret, JWT, signing key, or webhook signing secret is reachable through any integriq tool
- @e2e exclude the MCP tool surface is consumed by an AI agent over the MCP protocol, not by a browser. The scenarios assert which tools are DERIVED from the schema declarations, which is a property of the derivation and not of any rendered page

#### Scenario: call_log is exposed because its secrets are stripped before storage
- **GIVEN** `CallService::buildResponseData()` redacts secret-bearing locations before the CallLog is persisted
- **WHEN** an agent calls `integriq.call_log.get`
- **THEN** the returned request/response carries no live secret
- **AND** the agent can still see the status code, status message, direction, and timing needed to triage the failure
- @e2e exclude the MCP tool surface is consumed by an AI agent over the MCP protocol, not by a browser. The scenarios assert which tools are DERIVED from the schema declarations, which is a property of the derivation and not of any rendered page

### Requirement: REQ-MCP-105 — Exactly six curated tools MUST exist, each an action over existing configuration or a payload-free read, with honest scope and reach

`IntegriqAgentTools` MUST expose exactly six tools: `integriq.runSynchronization`,
`integriq.testSynchronization`, `integriq.testSource`, `integriq.replayDeadLetters`,
`integriq.discardDeadLetters` and `integriq.listDeadLetters`, each with the scope, reach
and approval class its scenario lists. Reach MUST use Hermiq's `ToolReachResolver`
vocabulary; every tool that calls a remote system MUST declare `external`. No other action MUST be added without a change to this requirement.

#### Scenario: the curated surface is exactly six tools with the declared metadata
- **WHEN** the tool list is enumerated
- **THEN** exactly six 2-segment `integriq.*` tools exist beside the 16 derived reads
- **AND** `integriq.runSynchronization` is scope `update`, reach `external`, approval-gated
- **AND** `integriq.testSynchronization` and `integriq.testSource` are scope `read`, reach `external`, confirm-classified
- **AND** `integriq.replayDeadLetters` is scope `update`, reach `external`, approval-gated, over a batch of ids
- **AND** `integriq.discardDeadLetters` is scope `delete`, reach `instance`, `destructiveHint: true`, approval-gated, over a batch of ids
- **AND** `integriq.listDeadLetters` is scope `read`, reach `instance`
- @e2e exclude covered by `tests/Unit/Mcp/IntegriqAgentToolsTest.php::testOpenRegisterFindsExactlySixToolsWithTheirScopeAndHints` and `tests/Unit/Mcp/McpToolSurfaceDeclarationTest.php::testTheReadSurfaceIsSixteenDeclaredReadsAndNothingCoded` (phpunit); OpenRegister's scanner finds exactly six 2-segment integriq tools beside the 16 derived reads, each with the listed scope, reach and approval class; the tool surface is read by an agent over MCP, not by a browser

#### Scenario: `forceDeletion` is unreachable through MCP
- **GIVEN** an agent calls `integriq.runSynchronization` with a `forceDeletion` argument
- **WHEN** arguments are validated
- **THEN** the call is rejected as invalid arguments and nothing is staged
- **AND** the deletion-ratio-guard override stays a human, UI-only act: `runSynchronization` never exposes `forceDeletion`, and runs with the sync-safety guardrails unchanged
- @e2e exclude covered by `tests/Unit/Mcp/IntegriqAgentToolsTest.php::testForceDeletionIsRefusedAndNothingIsStaged` (phpunit); backend behaviour with no browser surface

#### Scenario: refused and deferred actions stay absent
- **WHEN** the tool list is enumerated
- **THEN** no tool exists for job enable/disable (refused: an object write)
- **AND** none exists for `resetCursor`, circuit-breaker trip/reset, contract activate/deactivate/execute, event-subscription management, environment promotion, or configuration import/export (deferred: each needs its own risk argument)
- @e2e exclude covered by `tests/Unit/Mcp/IntegriqAgentToolsTest.php::testOpenRegisterFindsExactlySixToolsWithTheirScopeAndHints` (phpunit); OpenRegister's own attribute scanner finds exactly the six curated tools on IntegriqAgentTools, none of them a job toggle, cursor reset, breaker, contract, subscription, promotion or config import/export

### Requirement: REQ-MCP-106 — Every curated tool MUST run the existing ADR-023 action check and delegate to the existing controller-backed service path

Before any staging or execution, each tool MUST call `ActionAuthService::requireAction()`
with its action id as the granting user of the agent's session, and MUST return the
matrix's forbidden error unchanged when denied. Execution MUST delegate to the same service
path the controllers use, so a request the UI path would refuse fails identically through MCP. Hermiq's grant/approval
layer and the ADR-023 matrix are independent and MUST both pass; neither may bypass the
other.

#### Scenario: the matrix denies before anything is staged
- **GIVEN** a granting user whose groups lack `synchronization.run`
- **WHEN** an agent invokes `integriq.runSynchronization`
- **THEN** `requireAction()` denies with the forbidden error and no proposal is staged
- **AND** each tool checks its own action id: `synchronization.run`, `synchronization.test`, `source.test` (existing seeds), or `sync-dead-letter.replay` / `sync-dead-letter.discard` (new, seeded `["admin"]` in `lib/actions.seed.json`)
- @e2e exclude covered by `tests/Unit/Mcp/IntegriqAgentToolsTest.php::testTheMatrixDeniesBeforeAnythingIsStagedAndTheDenialIsRecorded` (phpunit); backend behaviour with no browser surface

#### Scenario: gate parity with the UI path
- **GIVEN** a synchronization whose test run the UI path refuses for a fixture user
- **WHEN** the same user's agent invokes `integriq.testSynchronization`
- **THEN** the tool returns the same domain error and no remote call is made
- **AND** the tools delegate to `SynchronizationsController::run()/test()`, `SourcesController::test()` and the audited dead-letter replay/discard paths of REQ-DLR-003/004/009/010, so guardrails, retry and terminal-state rules run unchanged

### Requirement: REQ-MCP-107 — Run, replay, and discard MUST be two-phase with a server-verified human approval bound to the batch

`runSynchronization`, `replayDeadLetters`, and `discardDeadLetters` MUST be two-phase:
phase 1 validates ids, passes REQ-MCP-106, and stages a proposal (tool, target ids,
requesting agent, granting user) without executing anything; phase 2 executes only when
presented with an approval token the server verifies was minted for a human approver
distinct from the acting agent, unexpired, and bound to that exact staged batch.

#### Scenario: the canonical nightly-triage chat flow
@e2e tests/e2e/spec-coverage/hermiq-ai-tooling.spec.ts
- **GIVEN** last night's synchronization dead-lettered 14 items
- **WHEN** an agent triages via the derived log reads and `listDeadLetters`, stages `replayDeadLetters` for the 14 ids, and an admin reviews and approves the batch in Hermiq
- **THEN** phase 2 replays each id through the audited replay path
- **AND** a batch the admin rejects replays nothing
- **AND** the batch is the approval unit: the admin saw the full id list, and reviewed dead-letter payloads in the existing DeadLetters UI, never through the agent
- @e2e tests/e2e/spec-coverage/hermiq-ai-tooling.spec.ts

#### Scenario: a token cannot be replayed onto another batch
- **GIVEN** an approval token minted for batch A
- **WHEN** phase 2 of batch B is invoked with it
- **THEN** execution is refused and batch B remains staged
- @e2e exclude covered by `tests/Unit/Mcp/IntegriqAgentToolsTest.php::testPhaseTwoRefusesAndTheBatchStaysStaged` (phpunit); backend behaviour with no browser surface

#### Scenario: an unapproved run never executes
- **GIVEN** a staged `runSynchronization` proposal with no token ever presented
- **WHEN** the staging period ends
- **THEN** no synchronization run occurred and the proposal is auditable as proposed-but-not-approved
- @e2e exclude covered by `tests/Unit/Mcp/IntegriqAgentToolsTest.php::testAnUnapprovedRunNeverRunsAndStaysAuditableAsProposed` (phpunit); backend behaviour with no browser surface

#### Scenario: a client without a token never executes
- **GIVEN** an MCP client other than Hermiq that holds no approval token
- **WHEN** it invokes phase 2 of `runSynchronization`, `replayDeadLetters` or `discardDeadLetters`
- **THEN** execution is refused, because the gate is enforced in Integriq's own tool path
- @e2e exclude covered by `tests/Unit/Mcp/IntegriqAgentToolsTest.php::testPhaseTwoRefusesAndTheBatchStaysStaged` (phpunit); backend behaviour with no browser surface

#### Scenario: tests and the dead-letter list are single-phase
- **WHEN** an agent invokes `testSynchronization`, `testSource` or `listDeadLetters`
- **THEN** the tool answers in one call, with no proposal staged and no token asked
- @e2e exclude covered by `tests/Unit/Mcp/IntegriqAgentToolsTest.php::testTestsAndTheDeadLetterListAnswerInOneCall` (phpunit); each answers with no proposal, binding or status and no staged agent_action

### Requirement: REQ-MCP-108 — Every invocation, including refusals, MUST be attributed to the agent principal in the audit trail

Every curated tool invocation MUST record the acting agent identity (from the MCP session
context), the granting user, the tool id, the outcome (denied by matrix / staged / approved
/ executed / refused-token), the proposal reference, and the approval token id where a gate
applies — alongside the existing audit fields the underlying service path already writes.

#### Scenario: an approved replay is traceable end to end
- **GIVEN** a dead letter replayed via an approved batch
- **WHEN** its audit trail is read
- **THEN** it names the agent, the granting user, the tool id, the batch reference, and the approval token id
- **AND** it reads as "agent A proposed, approver B approved, on behalf of user C", never as a purely human act; an executed run reads the same way
- @e2e exclude covered by `tests/Unit/Mcp/IntegriqAgentToolsTest.php::testAnApprovedBatchReplaysEachIdAsTheGrantingUserAndIsTraceable` (phpunit); backend behaviour with no browser surface

#### Scenario: a matrix refusal is auditable
- **GIVEN** an invocation denied by `requireAction()`
- **WHEN** the audit trail is read
- **THEN** the denied attempt is present with agent and granting user
- @e2e exclude covered by `tests/Unit/Mcp/IntegriqAgentToolsTest.php::testTheMatrixDeniesBeforeAnythingIsStagedAndTheDenialIsRecorded` (phpunit); backend behaviour with no browser surface

### Requirement: REQ-MCP-109 — The dead-letter read MUST be payload-free, and no tool may return or accept payload content

`integriq.listDeadLetters` MUST be the only dead-letter-reading tool and MUST return per
row exactly: `id`, `store` (`sync`/`event`), the `synchronization` or `subscription`
reference, `phase`, `error` (truncated to a fixed length), `attempts`/`retryCount`,
`status`, `created`, `replayedAt`, `discardedAt`. It MUST NOT return `payload` or
`lastResponse`, and no curated tool MUST accept payload content as an argument
(replay/discard take ids only).

#### Scenario: triage works on metadata alone
- **GIVEN** pending dead letters with upstream error responses
- **WHEN** an agent calls `integriq.listDeadLetters` filtered by synchronization and status
- **THEN** each row carries the projection above and no `payload` or `lastResponse` key
- @e2e exclude covered by `tests/Unit/Mcp/IntegriqAgentToolsTest.php::testTheDeadLetterListCarriesExactlyTheProjection` (phpunit); backend behaviour with no browser surface

#### Scenario: no derived dead-letter tool exists
- **WHEN** the tool list is enumerated
- **THEN** no `integriq.sync_item_dead_letter.*` or `integriq.event_message.*` tool exists: neither schema may gain the `x-openregister-mcp` dialect
</content>
- @e2e exclude covered by `tests/Unit/Mcp/IntegriqAgentToolsTest.php::testNoDeadLetterSchemaDeclaresTheMcpDialect` (phpunit); backend behaviour with no browser surface

