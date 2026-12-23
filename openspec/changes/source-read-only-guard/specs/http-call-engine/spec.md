# http-call-engine (delta)

## ADDED Requirements

### Requirement: A read-only source sends only reads (REQ-ROG-001)

A source whose stored `readOnly` is set to anything but absent, null or the boolean `false`
(the switch fails closed) MUST NOT send any request other than
a GET, except the calls it declares in `readOnlyAllow`. Each declared call is a method and
an exact endpoint path; the method matches in any case and the endpoint matches on its path
without query string or fragment. A GET that carries a method-override header
(`X-HTTP-Method-Override`, `X-HTTP-Method` or `X-Method-Override`, any case) MUST be refused
as well.

The engine MUST decide on the method it would send after every override is applied (the
caller's or flow node's method, and `createMethod`, `updateMethod`, `destroyMethod`,
`listMethod` and `readMethod` from the source or the call configuration), and MUST decide
before any credential is resolved and before any request is built. It MUST read `readOnly`
and `readOnlyAllow` from the source as stored, so nothing in a call configuration, a flow
or a synchronization can lift the guard. The same rule MUST hold for synchronous,
asynchronous and relayed calls.

A refused call MUST send nothing. It MUST be logged as a warning naming the source and the
method and path, and recorded as a call log with status 403 whose status message says the
source is read-only.

#### Scenario: A write to a read-only source is refused
- @e2e exclude covered by `tests/Unit/Service/CallServiceReadOnlySourceTest.php::testAWriteIsRefusedBeforeAnythingIsSent` (phpunit)
- GIVEN a source with `readOnly: true` and `readOnlyAllow` [`POST /v1/session`, `DELETE /v1/session`]
- WHEN a flow node calls it with POST, PUT, PATCH or DELETE on `/v1/mutation`
- THEN no request leaves the process
- AND a 403 call log says the source is read-only
- @e2e exclude covered by `tests/Unit/Service/CallServiceReadOnlySourceTest.php::testAWriteIsRefusedBeforeAnythingIsSent` (phpunit); a write sends nothing and leaves a 403 call log

#### Scenario: A flow edited after import cannot write
- @e2e exclude covered by `tests/Unit/Service/CallServiceReadOnlySourceTest.php::testAnEditedFlowCannotWrite` (phpunit)
- GIVEN the same source
- WHEN the call configuration sets `destroyMethod: DELETE`, `readOnly: false`, or a method-override header
- THEN the call is refused as above
- @e2e exclude covered by `tests/Unit/Service/CallServiceReadOnlySourceTest.php::testAnEditedFlowCannotWrite` (phpunit); destroyMethod, readOnly false and method override are refused

#### Scenario: Reads and the declared session calls go out
- @e2e exclude covered by `tests/Unit/Service/CallServiceReadOnlySourceTest.php::testAReadAndTheDeclaredSessionCallsGoOut` (phpunit)
- GIVEN the same source
- WHEN it is called with GET on `/v1/mutation?limit=2000`, or POST or DELETE on `/v1/session`
- THEN the request is sent with that method
- @e2e exclude covered by `tests/Unit/Service/CallServiceReadOnlySourceTest.php::testAReadAndTheDeclaredSessionCallsGoOut` (phpunit); GET and the declared session calls are sent

#### Scenario: A source that is not read-only is unchanged
- @e2e exclude covered by `tests/Unit/Service/CallServiceReadOnlySourceTest.php::testAnUnguardedSourceStillWrites` (phpunit)
- GIVEN a source without `readOnly`, or with `readOnly` null or `false`
- WHEN it is called with POST
- THEN the request is sent as before
- @e2e exclude covered by `tests/Unit/Service/CallServiceReadOnlySourceTest.php::testAnUnguardedSourceStillWrites` (phpunit); a source without the switch still writes

### Requirement: The guard survives a source schema that lags (REQ-ROG-002)

The read-only switch MUST NOT depend on a stored `source` schema that declares `readOnly` and `readOnlyAllow`. Those properties arrive with a register fragment that loads on an app upgrade or a repair; on an instance whose stored schema predates it, OpenRegister drops them from a saved source as undeclared properties, and the guard would see a writable source.

- The guard MUST also read `readOnly` and `readOnlyAllow` inside the source's free-form `configuration`, which is always stored. Either place switches the guard on (fail closed, ADR-102). The top-level `readOnlyAllow` is used when it is stored, else the configuration's; the two lists never add up.
- The configuration import and its preview MUST refuse, before anything is written, a source document that sets `readOnly` (any value but absent, null or false) or `readOnlyAllow` at its top level, when the stored source schema does not declare both properties or cannot be read. The refusal names the source, what the schema lacks, and how to load it (an app upgrade or `occ maintenance:repair`).
- A setup check MUST name the guard properties the stored source schema lacks, as an error, so the administrator learns it before an import.
- `occ integriq:register:import` MUST run the register import the upgrade runs, on demand; with `--force` it imports even when the stored register has the same version, so an operator can bring a lagging schema up to date.
- A read-only configuration package SHOULD carry the switch in both places.

#### Scenario: A source whose schema dropped the switch stays read-only
- @e2e exclude covered by `tests/Unit/Service/Call/ReadOnlySourceTest.php::testTheSwitchInTheConfigurationGuardsTheSource` (phpunit)
- GIVEN a stored source with no top-level `readOnly`, and `configuration.readOnly: true` with a declared login
- WHEN a flow sends a POST to another endpoint
- THEN the call is refused before it is built, and the declared login still goes out
- @e2e exclude covered by `tests/Unit/Service/Call/ReadOnlySourceTest.php::testTheSwitchInTheConfigurationGuardsTheSource`; `tests/Unit/Service/CallServiceReadOnlySourceTest.php::testAnUndeclaredSessionLoginSendsNothing` (phpunit); the switch in the configuration guards the source

#### Scenario: An import onto a lagging schema is refused
- @e2e exclude covered by `tests/Unit/Service/Call/ReadOnlyImportGuardTest.php::testALaggingSchemaRefusesReadOnlySources` (phpunit)
- GIVEN a stored source schema without `readOnly` and `readOnlyAllow`
- WHEN a configuration whose source sets `readOnly: true` is previewed or imported
- THEN both refuse with a message naming the source and the missing properties, and nothing is written
- @e2e exclude covered by `tests/Unit/Service/Call/ReadOnlyImportGuardTest.php::testALaggingSchemaRefusesReadOnlySources` (phpunit); a read-only source onto a lagging schema is refused

#### Scenario: The administrator is told
- @e2e exclude covered by `tests/Unit/Service/Call/SourceGuardSchemaTest.php::testTheSetupCheckTellsTheAdministrator` (phpunit)
- GIVEN a stored source schema without `readOnlyAllow`
- WHEN the setup checks run
- THEN the integriq read-only sources check reports an error naming `readOnlyAllow`
- @e2e exclude covered by `tests/Unit/Service/Call/SourceGuardSchemaTest.php::testTheSetupCheckTellsTheAdministrator` (phpunit); the setup check names readOnlyAllow
