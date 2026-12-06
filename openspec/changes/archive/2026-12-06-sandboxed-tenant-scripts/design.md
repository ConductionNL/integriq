# Design: sandboxed-tenant-scripts

Status: designed 5 Dec 2026 (lane or-x2, task 1). Written on 1 Oct 2026 to
keep Ruben's decision (DECISIONS row 36: "later, sandboxed") from being
lost; the answers below are task 1.

## Questions the design must answer
1. The runtime: a WebAssembly host (for example a JavaScript engine
   compiled to WASM), a locked-down Deno or Node sidecar, or an ExApp.
   Criteria: isolation without trusting the script, a start-up cost that
   fits a request (tens of milliseconds), and an image the fleet can ship.
2. The contract across the boundary: request and answer as JSON in, JSON
   out; which headers and parameters a script may read and change.
3. Limits and their defaults: CPU time, memory, wall clock, output size.
4. Who may write a script: admin only (the rule schema is admin-written
   today), and whether a script needs a second person's approval before it
   runs on a public endpoint.
5. How the refusal in REQ-GTP-003 changes: the new rule type gets its own
   name, so `javascript` stays refused and an old rule never runs by
   accident.

## Answers (5 Dec 2026)

### A-1: the runtime is OpenRegister's `flow-code-runner` ExApp

OpenRegister already ships the runtime this change asked for:
`exapps/flow-code-runner` (openregister `flow-code-step-in-a-sidecar`), a
Node 22 ExApp that runs each call in a fresh `isolated-vm` isolate and
disposes it afterwards. No `require`, no `process`, no file system, no
`fetch` unless the call lists egress hosts. It is registered through
AppAPI, so it runs as a container next to Nextcloud and the fleet already
builds one image for it. Integriq uses the same ExApp instead of shipping a
second runtime: one image, one set of limits, one place to patch.

Measured 5 Dec 2026 on the runner at openregister main (Node 22.23,
isolated-vm 5.0.4, 4 vCPU sandbox), calling `runCode()` directly: a fresh
isolate plus a small reshape costs 5.6 ms on the first call and 2.5 ms
median (p95 3.0 ms) over the next 50. An endless loop with a 200 ms limit
fails at 203 ms with "the code ran longer than 200 ms"; an allocation loop
with a 16 MB limit fails at 54 ms with "the code used more than 16 MB of
memory"; `fetch` without egress is `not defined`. The AppAPI hop adds one
local HTTP request on top. Both are well inside the tens of milliseconds a
request can carry.

Rejected: a WebAssembly engine inside PHP (still the PHP process, and a
second runtime to ship), a bare Deno or Node sidecar (a new image and its
own auth, where AppAPI already signs the call), V8Js or `eval` (out of
scope by the proposal).

Integriq talks to the runner the way OpenRegister does: through AppAPI's
`PublicFunctions::exAppRequest()`, resolved lazily, with a cached health
probe. The runner's `POST /run` body is the contract; integriq does not
type against OpenRegister's internal `CodeRunnerClient` (not a published
contract), so neither app depends on the other's classes.

### A-2: the contract across the boundary

One call per rule run, in the runner's `perItem` mode with one item:

- In: `item` is `{ timing, method, path, query, headers, body }` for a
  `before` rule; an `after` rule also gets `status`. Header names are
  lower-cased. Headers that carry credentials (`authorization`, `cookie`,
  `proxy-authorization`, `x-api-key` and any header the endpoint's
  authentication rule reads) are removed before the call, so a script never
  sees a secret.
- Out: the script returns the item (or changes it in place). The item is the
  request itself, not a `{json}` wrapper: the runner hands each item to the
  script unchanged (found live, 6 Dec 2026). Integriq takes
  back `query`, `headers` and `body`, and `status` on an `after` rule.
  Anything else the script set is ignored. A credential header the script
  adds is dropped. `method` and `path` are read-only: routing is decided
  before the rules run.
- `console.*` lines come back as the runner's `logs` and go into the call
  log entry of the run, beside the duration and the outcome.

### A-3: limits and their defaults

- Wall clock 1,000 ms and memory 32 MB per run by default. A request path
  is tighter than a flow step (5,000 ms, 64 MB).
- The administrator sets instance ceilings in integriq's settings
  (`script_max_timeout_ms`, default 5,000; `script_max_memory_mb`, default
  64). A rule above a ceiling is refused at save, naming the ceiling. The
  runner refuses anything above its own ceilings (30,000 ms, 256 MB), so a
  run is bounded twice.
- CPU time is bounded by the wall clock: an isolate runs on one thread and
  `isolated-vm` stops it at the timeout.
- Output: the returned item is at most 1 MB as JSON; a larger answer fails
  the run.
- Egress: none, always. Integriq never passes `limits.egress`, so `fetch`
  does not exist in a script. Reaching another system stays the job of a
  source and a mapping.

A run that exceeds a limit fails the request with HTTP 500 and the runner's
message ("the code ran longer than 1000 ms"), as any failing rule does
(REQ-RULE-001), and leaves a call log entry.

### A-4: who may write a script

Administrators only, as every rule today (the rule schema is admin-written,
REQ-RULE-UI-001). No second person's approval in this change: a script rule
is as powerful as a mapping or a `save_object` rule on the same endpoint,
which need none either. What the change adds instead is traceability: the
rule's audit trail keeps the source, and every run's call log entry keeps
the source hash, so a reviewer can tell exactly what ran. A four-eyes step
can be layered on later through OpenRegister's approval chain without
changing the rule type. (Recorded as a lane decision; the conservative
part is that nothing below admin can write one.)

### A-5: the refusal in REQ-GTP-003 stays

The new rule type is named `script`. `javascript` stays refused exactly as
REQ-GTP-003 says, in the editor, in the register's enum and at run time, so
an old rule never runs by accident and nothing revives it. Without the
runner (not installed, disabled, or its health check failing) the `script`
type is not offered in the editor, a `script` rule is refused at save, and
an existing one fails at run time with a message naming `flow-code-runner`.
