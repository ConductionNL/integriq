# Tasks: hermiq-ai-tooling

## Implementation Tasks

### Task 1: `IntegriqAgentTools` with six `#[McpTool]` methods + scannable-services registration
- **spec_ref**: `openspec/changes/hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-105--exactly-six-curated-tools-must-exist-each-an-action-over-existing-configuration-or-a-payload-free-read-with-honest-scope-and-reach`
- **files**: `lib/Mcp/IntegriqAgentTools.php` (new), `lib/Mcp/IntegriqScannableServices.php` (new), `lib/Mcp/McpArgumentValidator.php` (new, decidesk pattern), `lib/AppInfo/Application.php`
- **acceptance_criteria**:
  - GIVEN the app boots WHEN the container resolves `IMcpScannableServices::integriq` THEN it returns `[IntegriqAgentTools::class]` and no `IMcpToolProvider::integriq` alias exists
  - GIVEN the tool catalogue WHEN enumerated THEN it contains exactly 22 integriq tools: 16 derived reads + `runSynchronization`, `testSynchronization`, `testSource`, `replayDeadLetters`, `discardDeadLetters`, `listDeadLetters`, all 2-segment ids
  - GIVEN each curated tool WHEN its metadata is read THEN scope/reach/hints match REQ-MCP-105 (run/test/replay = reach `external`; discard = `delete` + `destructiveHint: true`), and the two gated-write descriptions and the destructive one name their approval gate
  - GIVEN `runSynchronization` WHEN called with a `forceDeletion` argument THEN it rejects with invalid-arguments and stages nothing
  - GIVEN the new PHP WHEN `composer check:strict` runs THEN it is clean
- [x] Implement
- [x] Test
      `tests/Unit/Mcp/IntegriqAgentToolsTest.php`: OpenRegister's own `AttributeToolScanner` (copied from openregister development 8e001f4ec1 into tests/stubs) finds exactly the six, with scope, hints and the approval gate in the descriptions; reach is in each description and `IntegriqAgentTools::REACH` (design D9); `forceDeletion` refused before anything is staged.

### Task 2: ADR-023 layering + delegation to the existing service paths — BLOCKS Task 3
- **spec_ref**: `openspec/changes/hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-106--every-curated-tool-must-run-the-existing-adr-023-action-check-and-delegate-to-the-existing-controller-backed-service-path`
- **files**: `lib/actions.seed.json`, `lib/Mcp/IntegriqAgentTools.php`, `tests/Unit/Mcp/`
- **acceptance_criteria**:
  - GIVEN `lib/actions.seed.json` WHEN read THEN it gains `sync-dead-letter.replay` and `sync-dead-letter.discard`, each `["admin"]`, and no existing row changes
  - GIVEN a granting user lacking the action WHEN any tool is invoked THEN `ActionAuthService::requireAction()` denies with its forbidden error before staging or execution
  - GIVEN a fixture where the UI path refuses a test run WHEN `testSynchronization` is invoked THEN the same domain error is returned and no remote call is made (gate-parity test)
  - GIVEN any tool WHEN its implementation is reviewed THEN execution goes only through the existing `SynchronizationService`/`CallService`/dead-letter replay-discard paths; no object write, no property argument, no direct ObjectService call
- [x] Implement
- [x] Test
      Real `ActionAuthService` on the real seed: a non-admin is denied before staging and the denial is recorded; a test run the app refuses fails with the same exception through the tool; each id runs through the controller's own service path as the granting user.

### Task 3: Two-phase batch approval for run/replay/discard, server-enforced
- **spec_ref**: `openspec/changes/hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-107--run-replay-and-discard-must-be-two-phase-with-a-server-verified-human-approval-bound-to-the-batch`
- **files**: `lib/Mcp/IntegriqAgentTools.php`, `lib/Service/` (staged-proposal handling), `tests/Unit/Mcp/`
- **acceptance_criteria**:
  - GIVEN phase 1 of run/replay/discard WHEN it completes THEN a staged proposal with the full id list exists and nothing executed
  - GIVEN phase 2 WHEN invoked without a token, with an expired token, with a token minted for the acting agent, or with a token bound to another batch THEN it is refused and nothing executes
  - GIVEN phase 2 WHEN invoked with a valid human-approver token bound to the batch THEN each id executes through Task 2's path
  - GIVEN `testSynchronization`, `testSource`, `listDeadLetters` WHEN invoked THEN they are single-phase
- [x] Implement
- [x] Test
      Against a Hermiq fake that answers the verification contract (design D7) with real Ed25519 signatures: phase 1 runs nothing; no token, a token for another batch, a rejected batch, an agent-approved batch, a stale and a forged verdict are refused and the batch stays staged; one approval runs its batch once; another agent cannot run it; an expired batch never runs.

### Task 4: Agent-principal attribution including refusals
- **spec_ref**: `openspec/changes/hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-108--every-invocation-including-refusals-must-be-attributed-to-the-agent-principal-in-the-audit-trail`
- **files**: `lib/Mcp/IntegriqAgentTools.php`, `tests/Unit/Mcp/`
- **acceptance_criteria**:
  - GIVEN any invocation (denied / staged / executed / token-refused) WHEN the audit trail is read THEN it carries agent identity, granting user, tool id, outcome, and (where applicable) proposal reference + approval token id
  - GIVEN the same replay performed through the DeadLetters UI WHEN audited THEN it carries no agent fields (control)
- [x] Implement
- [x] Test
      Every record written in the tests is validated against the merged register (`agent_action`); the approved replay names agent, granting user, approver, approval and tool.

### Task 5: Payload-free `listDeadLetters` projection
- **spec_ref**: `openspec/changes/hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-109--the-dead-letter-read-must-be-payload-free-and-no-tool-may-return-or-accept-payload-content`
- **files**: `lib/Mcp/IntegriqAgentTools.php`, `tests/Unit/Mcp/`
- **acceptance_criteria**:
  - GIVEN seeded sync and event dead letters WHEN the tool runs THEN each row's key set equals exactly the REQ-MCP-109 projection (assert equality, not presence) and contains no `payload`/`lastResponse`
  - GIVEN `error` longer than the fixed limit WHEN returned THEN it is truncated
  - GIVEN the catalogue WHEN enumerated THEN no `integriq.sync_item_dead_letter.*` or `integriq.event_message.*` tool exists; `lib/Settings/integriq_register.json` carries no dialect on either schema
- [x] Implement
- [x] Test
      Key-set equality with `DeadLetterProjection::KEYS` for sync and event rows; no payload or lastResponse text reaches a row; error cut at 200.

### Task 6: Hermiq classification check + chat-scenario e2e + docs
- **spec_ref**: `openspec/changes/hermiq-ai-tooling/specs/openconnector-mcp-tool-surface/spec.md#requirement-req-mcp-107--run-replay-and-discard-must-be-two-phase-with-a-server-verified-human-approval-bound-to-the-batch`
- **files**: `tests/e2e/spec-coverage/hermiq-ai-tooling.spec.ts` (new), `docs/`, `CHANGELOG.md`
- **acceptance_criteria**:
  - GIVEN Hermiq enumerates the integriq tools WHEN the six are classified THEN run/replay/discard are default-denied writes and run/test/replay show reach `external` (verified once against a live Hermiq, recorded in the change)
  - GIVEN the e2e suite WHEN it runs THEN the nightly-triage flow passes: dead letters listed payload-free → batch staged → approved in Hermiq → replayed (visible in the DeadLetters UI); a rejected batch replays nothing
  - GIVEN `docs/` WHEN read THEN it records the tool table (scope × reach × gate × action id), the payload firewall, the refused/deferred action list with reasons, and the three chat scenarios
  - GIVEN `CHANGELOG.md` WHEN read THEN it records the governed action surface and the two new action-matrix rows
  - Contract half (DECISIONS 31/40, hermiq#1045 built in hermiq PR #1048), done: `tests/Unit/Mcp/HermiqVerdictContractTest.php` runs integriq's `ApprovalVerdictVerifier` against Hermiq's real `ApprovalVerdictService` and `ApprovalVerdictSigner` (copied unchanged but for spec tags into `tests/stubs/Hermiq/`), through JSON, with the public key read from the app value Hermiq writes (`hermiq/approval_verdict_public_key`). It covers an approved batch, all six Hermiq refusal reasons, a verdict re-signed by another key and a replayed verdict. The live classification check remains open. E2e half, written 17 Nov: `tests/e2e/spec-coverage/hermiq-ai-tooling.spec.ts` drives the flow over OpenRegister's MCP endpoint (the six tools listed; `listDeadLetters` payload-free; `replayDeadLetters` staged, the Hermiq `toolcall` approval seeded and approved by the admin through Hermiq's approval endpoint, replayed once, a second run refused, the row on the Dead letters page; a denied batch replays nothing; an approval does not run another batch). The chat itself needs a model, so the agent's calls are made directly. Not run yet: it needs an instance with Hermiq; unticked until it passes there.
  - Docs half, done: `docs/features/ai-agent-tools.md` (tool table with scope, reach, gate and action id; the payload firewall; the refused and deferred lists with reasons; the three chat scenarios), a row in `docs/features/README.md`, and the governed action surface with the two new action-matrix rows under Unreleased in `CHANGELOG.md`. Facts checked against `IntegriqAgentTools::BATCH_CAP`, `AgentBatchGate::PROPOSAL_TTL`, `DeadLetterProjection::ERROR_LENGTH` and `lib/actions.seed.json`.
- [x] Implement
- [x] Test
  - Live 30 Nov 2026 (help-integriq-1): sandbox Nextcloud 34.0.6 on MariaDB (php -S), OpenRegister main, integriq development dbdc4d89, hermiq development. `tests/e2e/spec-coverage/hermiq-ai-tooling.spec.ts` 10/10 twice in a row (5 tests in each of the two Playwright projects: six tools listed with the three approval descriptions, listDeadLetters payload-free, a staged replay approved in Hermiq replays once and shows on the Dead letters page, a denied batch replays nothing, an approval does not run another batch). The first run refused the approved replay with `hermiq-unreachable`: Nextcloud's HTTP client refuses local addresses, and the sandbox serves Hermiq on localhost; with `allow_local_remote_servers` set it passed. A sandbox setting, not an app red (an instance calls Hermiq on its own public URL).
  - The classification check, against the live Hermiq: the six tools from OpenRegister's live `tools/list`, classified by Hermiq's own `ToolClassificationService::isSideEffecting()` and OpenRegister's `ToolGrantResolver` / `ToolReachResolver` as Hermiq calls them. runSynchronization (scope update), replayDeadLetters (update) and discardDeadLetters (delete, destructiveHint) are write/destructive and need an explicit grant (default-denied); runSynchronization, testSynchronization, testSource and replayDeadLetters resolve to reach `external`. testSynchronization, testSource and listDeadLetters are reads (`isWriteOrDestructive` false). Recorded gap, fail-closed: OpenRegister's MCP listing carries no `reach` key (its McpTool attribute has none, see `IntegriqAgentTools::REACH`), so Hermiq resolves all six to `external`, also discardDeadLetters and listDeadLetters, which declare `instance`; both therefore need an explicit grant too. Stricter than declared, never looser; it closes once OpenRegister lists a declared reach.

## Verification
- [x] All tasks checked off
- [x] `openspec validate hermiq-ai-tooling --type change --strict` passes
- [x] Manual testing against acceptance criteria (matrix denial, rejected batch, approved batch, token replay, `forceDeletion` rejection)
      30 Nov 2026 on the sandbox above, over OpenRegister's MCP endpoint: a plain user calling runSynchronization, replayDeadLetters, discardDeadLetters and testSource is refused by the matrix (`Action 'synchronization.run' requires admin rights`, likewise `sync-dead-letter.replay`, `sync-dead-letter.discard`, `source.test`); runSynchronization with `forceDeletion: true` is refused (`forceDeletion is not available to agents; the deletion guard override stays a human act in the app.`); the rejected batch, the approved batch and the approval replay are the e2e's three flow tests, green.
- [x] Code review against spec requirements (29 Nov 2026). Read against
      REQ-MCP-101 to 109: the eight dialect schemas declare `search` and `get`
      only (16 derived reads, no write verb, none on `sync_item_dead_letter`
      or `event_message`); `IMcpScannableServices::integriq` is the only
      registration (`McpRegistrar`); the six tools carry the listed scope,
      reach and hints; each of the five gated actions calls `requireAction()`
      before anything is found or staged and records the denial; run, test and
      the two dead-letter actions go through the controllers' own paths
      (`synchronize()` with `forceDeletion: false`, `SourceTestService::run()`,
      `replayMessage()` / `discardMessage()` as the granting user); phase 2 is
      refused unless the staged batch matches tool, store, agent, granting
      user and the sorted ids, is fresh, and Hermiq's signed verdict names an
      approver who is not the acting agent; `DeadLetterProjection` answers
      exactly its twelve keys. No defect found. Two points are design
      decisions rather than gaps, recorded here so nobody files them again:
      `listDeadLetters` checks no matrix action and reads under the user's
      register rights (design D9), while the Dead letters page is
      admin-only; and the agent is named by the `agentId` argument, not by
      the MCP session (design D7/D9), because OpenRegister's MCP call passes
      no agent identity.

## Tests (company-wide ADR-009)

- [x] PHPUnit unit tests for metadata, argument validation, matrix layering, gate parity, two-phase state machine, token binding, attribution, and projection key-set (`tests/Unit/Mcp/`, Tasks 1–5); zero new failures vs a self-measured baseline
- [x] Browser tests (Playwright MCP): `tests/e2e/spec-coverage/hermiq-ai-tooling.spec.ts` (Task 6): run live 25 Nov 2026 on NC 34 + MariaDB with hermiq development, 5/5. The run found the first approval on an instance refused with `no-verifier-key` (Hermiq makes its key during the verdict request; the verifier now reloads the app values once), and corrected the spec to OpenRegister's listing (tools by `id`, `readOnlyHint` on the descriptor), the dead letter schema (`attempts` is a list) and the dead letters page (the synchronization tab).
- [x] All tests pass (`composer test`): `composer check:strict` ALL CHECKS PASSED on development f78f9b74 (PHPUnit 11293, 0 failures), 29 Nov 2026
- Newman/Postman: N/A — no Integriq HTTP endpoint is added; the MCP surface is served by OpenRegister's `/api/mcp`, and the delegated controller paths keep their existing collection coverage.

## Documentation (company-wide ADR-010)

- [x] Feature documentation updated in `docs/` (Task 6)
- [x] Screenshot — N/A for Integriq UI: the approval flow lives in Hermiq; replay results use the existing DeadLetters UI.

## i18n (company-wide hydra ADR-007)

- [x] N/A — tool descriptions and staged-proposal fields are agent-facing/backend prose, not UI copy; approval-flow copy is Hermiq's. The two new action ids appear in the existing Action authorization admin UI, which renders ids verbatim like the existing rows.
