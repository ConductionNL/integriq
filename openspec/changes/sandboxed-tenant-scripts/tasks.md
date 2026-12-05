# Tasks: sandboxed-tenant-scripts

### Task 1: Design the isolated runtime
- [x] Answer the five questions in design.md, with a measured start-up
      cost for the chosen runtime, and write the spec delta (a new
      requirement in rule-pipeline beside REQ-GTP-003).
  > 2026-12-05 (or-x2): design.md "Answers": the runtime is OpenRegister's `flow-code-runner` ExApp (isolated-vm, one isolate per call), reached through AppAPI like OpenRegister does. Measured on openregister main: 5.6 ms first call, 2.5 ms median (p95 3.0 ms); a loop stops at its 200 ms limit, a 16 MB allocation overrun fails at 54 ms, no `fetch` without egress. New type `script`, `javascript` stays refused. Spec delta `specs/rule-pipeline/spec.md`: REQ-GTP-004 (runs in the runner, no credentials, no network, call log), REQ-GTP-005 (limits), REQ-GTP-006 (absent runner), REQ-GTP-007 (the request as data, no credentials).

### Task 2: The script rule and its runtime
- [x] Implement the rule type, the sidecar client and the limits.
  > 2026-12-05 (or-x2), part built: `lib/Service/Script/ScriptRule.php` (credential headers stripped, no egress, takes back query/headers/body and status on an after rule, limits refused above the ceilings, 1 MB answer cap, source hash for the call log), `ScriptRunnerClient` (AppAPI to `flow-code-runner`, cached health probe) aliased to `ScriptRunnerInterface` in `Application`. Then wired: `EndpointService::processScriptRule()` dispatches `script` (method, path, parameters as `query`, headers, body; takes back parameters, headers and body; limits above the instance ceilings refused (app config `script_max_timeout_ms` default 5,000, `script_max_memory_mb` default 64); duration, source hash and log lines logged), `script` in the register's rule `type` enum (`RuleTypeRefusesJavaScriptTest` accepts it, `javascript` still refused). Tests: `ScriptRuleTest` 8/8, `EndpointServiceScriptRuleTest` 3/3, `RuleTypeRefusesJavaScriptTest` 3/3 (PHPUnit 10, PHP 8.3).
  > 2026-12-05 (or-x2, run 9): every run is a `call_log` row (`EndpointService::recordScriptRun()`: target `flow-code-runner`, status 200/500, `durationMs`, source hash, rule, endpoint, timing, up to 100 log lines; skipped on a dry run). `ScriptRuleGuardListener` refuses at save, on create and update, a `script` rule when the runner is absent (`script_runner_absent`, naming `flow-code-runner`), without a script, or with limits above the instance ceilings (`script_limit_above_ceiling`, naming the ceiling). Tests: `ScriptRuleGuardListenerTest` 3/3, `EndpointServiceScriptRuleTest` 5/5 (two new: a call log row per run, a failed row on a failed run), AppInfo 56/56 (registration order fixture now carries the #4369 alias too), EventListener 349/349.
- [ ] Test: a script that loops, allocates or reaches for the network
      fails within its ceiling; a well-behaved script reshapes the answer.
  > 2026-12-05 (or-x2): the runner half was measured against openregister's `flow-code-runner` (`runCode()`: loop stopped at 203 ms of a 200 ms limit, 16 MB overrun at 54 ms, `fetch` not defined); the integriq half is covered with a stub runner. Open: one run through AppAPI with the ExApp registered on a live instance.

### Task 3: Editor, docs and release note
- [x] Offer the rule type in the rule editor only when the runtime is
      enabled; document the contract; release note.
  > 2026-12-05 (or-x2, run 9): `ScriptRuntimeStateListener` provides the lazy initial state `script_runtime` on integriq's page; `offeredActionTypes()` in `ruleDraft.js` drops `script` without it (both the detail page picker and the Rules modal), `javascript` stays out either way. `ScriptForm.vue` edits `source`, `timeoutMs` and `memoryMb` at the root of `configuration`, which is what the handler reads. Docs: "Script Rules" in `docs/features/rules.md`; release note in `CHANGELOG.md` (Unreleased, Added). en/nl strings added. vitest 232/232 on the rule specs (new: script offered only with the runner, never javascript), eslint 0 errors.
