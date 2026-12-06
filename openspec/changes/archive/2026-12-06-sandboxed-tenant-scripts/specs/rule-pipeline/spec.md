# rule-pipeline Specification

## Purpose

A script rule lets an administrator reshape a request or an answer with a few lines of JavaScript, run outside Nextcloud in the `flow-code-runner` ExApp. REQ-GTP-003 stays: the old `javascript` rule is still refused.

## ADDED Requirements

### Requirement: A script rule runs in the isolated runner (REQ-GTP-004)

Integriq MUST run a rule of type `script` in the `flow-code-runner` ExApp, one fresh isolate per run, and MUST NOT run its source in the Nextcloud process.
The run MUST have no network: integriq MUST NOT pass egress hosts to the runner.
Every run MUST leave a call log entry with its duration, its outcome, the source hash and the script's log lines.

#### Scenario: a script reshapes the body
- GIVEN an endpoint with a `before` rule of type `script` whose source adds `reshaped: true` to the body
- WHEN a request reaches the endpoint
- THEN the next rule sees the body with `reshaped: true`
- AND the call log entry of the run names the duration, the outcome and the source hash
- @e2e exclude backend rule execution; covered by PHPUnit with a stub runner

### Requirement: A script sees the request as data without credentials (REQ-GTP-007)

The script MUST receive `timing`, `method`, `path`, `query`, `headers` and `body` (and `status` on an `after` rule) as data, with credential headers removed.
Integriq MUST take back only `query`, `headers` and `body` (and `status` on an `after` rule), and MUST drop a credential header the script adds.

#### Scenario: a script never sees a credential
- GIVEN a request with an `Authorization` header
- WHEN a `script` rule runs on it
- THEN the item sent to the runner carries no `authorization` header
- AND a credential header the script adds is not applied
- @e2e exclude backend rule execution; covered by PHPUnit asserting the runner request

### Requirement: A script that exceeds a limit fails the request (REQ-GTP-005)

A `script` rule MUST run within its time and memory limits (defaults 1,000 ms and 32 MB), capped by the instance ceilings in integriq's settings; a rule whose limits exceed a ceiling MUST be refused at save, naming the ceiling.
A run that loops past its time limit, allocates past its memory limit, returns more than 1 MB, or reaches for the network MUST fail the request with the runner's message, as a failing rule does (REQ-RULE-001).

#### Scenario: an endless loop stops at the limit
- GIVEN a `script` rule whose source loops forever, with a 200 ms limit
- WHEN a request reaches the endpoint
- THEN the request fails within about 200 ms plus the runner hop
- AND the answer says the code ran longer than 200 ms
- @e2e exclude needs the runner ExApp; covered by PHPUnit with a stub runner and by the runner's own test suite

#### Scenario: a script reaches for the network
- GIVEN a `script` rule whose source calls `fetch`
- WHEN it runs
- THEN the run fails because `fetch` does not exist in the script

### Requirement: Without the runner the script rule is not offered (REQ-GTP-006)

When the `flow-code-runner` ExApp is not installed, not enabled or fails its health check, integriq MUST NOT offer the `script` type in the rule editor, MUST refuse to store a `script` rule, and MUST fail an existing `script` rule at run time with a message naming `flow-code-runner`.
The `javascript` type MUST stay refused whether or not the runner is present (REQ-GTP-003).

#### Scenario: an instance without the runner
- GIVEN an instance where `flow-code-runner` is not installed
- WHEN an administrator opens the rule type list
- THEN `script` is not in it
- AND JavaScript is not in it either
- @e2e exclude editor option list; covered by vitest on the rule type list with the runner flag off
