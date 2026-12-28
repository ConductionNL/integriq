# environment-status-sources Specification

## Purpose
Lets stackiq read the status of Nextcloud environments through integriq: a probe that reports a down source as data with its latency and certificate end, the latency of a source call, Store templates for Nextcloud instances, and the environment mappings that never overwrite what staff own.

## Requirements

### Requirement: REQ-ESS-001 A probe reports a down source as data, with latency and certificate end

Integriq SHALL offer a flow node `openconnector.source-probe` that calls a configured source once per item through the governed source call and writes `up`, `status`, `latencyMs`, `body`, `error`, `certificateValidUntil` and `checkedAt` onto the item. A source that answers with a non-2xx status or does not answer at all SHALL be written as `up: false` and SHALL NOT fail the run. The certificate end SHALL be read from the host of the source's own base URL, also when the certificate is expired.

#### Scenario: A host in maintenance is down, and the run goes on
@e2e exclude server-side flow node without a UI of its own, covered by SourceProbeNodeTest
- **GIVEN** a probe step on the source of `zuiddrecht.conduction.cloud` with endpoint `/status.php`
- **WHEN** the host answers 503
- **THEN** the item carries `up: false` and status 503, and the next step runs

#### Scenario: A host that answers reports its latency and certificate end
@e2e exclude server-side flow node without a UI of its own, covered by SourceProbeNodeTest and PeerCertificateReaderTest
- **GIVEN** a probe step on a source whose host answers in 42 ms with a certificate ending 1 March 2027
- **WHEN** the step runs
- **THEN** the item carries `up: true`, `latencyMs: 42` and `certificateValidUntil` 1 March 2027

### Requirement: REQ-ESS-002 A source call reports how long it took

`openconnector.source-call` SHALL add `latencyMs` to its response: the duration the call log measured, in whole milliseconds, or null when the call log holds none.

#### Scenario: The call log measured 123.6 ms
@e2e exclude server-side flow node without a UI of its own, covered by SourceCallNodeTest
- **GIVEN** a source call whose call log holds a response time of 123.6 ms
- **WHEN** the step writes its response
- **THEN** the response carries `latencyMs: 124`

### Requirement: REQ-ESS-003 The Store offers templates to read Nextcloud instances

The connector Store SHALL offer a `nextcloud-instance` template (basic auth through the credential broker, for instances the operator runs) and a `nextcloud-public` template (no auth, for the availability probe and for self-hosted instances read without installing anything there). Neither SHALL carry a credential, and both SHALL ship disabled.

#### Scenario: An administrator instantiates the public template
@e2e exclude Store cards are covered by the connector-catalogue e2e suite and validate-connector-templates
- **GIVEN** the Store
- **WHEN** an administrator instantiates `nextcloud-public` and sets the host
- **THEN** a disabled source without credentials exists that reads `status.php` without signing in

### Requirement: REQ-ESS-004 Integriq ships the environment mappings and never writes what staff own

Integriq SHALL seed mappings and dormant synchronizations for the instance inventory, the workplace and certificate checks and the self-hosted version pull, for stackiq's flows to apply by slug. Every mapping SHALL declare an owner for every field. A mapping SHALL NOT map an environment's client, client name, package, subscription, support tier or hosting party, and SHALL write name, kind, source and status only when the environment is created, with status `planned`.

#### Scenario: A newly seen instance waits for a client
@e2e exclude server-side mapping without a UI of its own, covered by EnvironmentStatusFeedsTest
- **GIVEN** the inventory of an instance stackiq has not seen before
- **WHEN** the inventory mapping runs on it
- **THEN** the result has status `planned`, no client, and the instance's version and apps

#### Scenario: A second run leaves staff fields alone
@e2e exclude server-side mapping without a UI of its own, covered by EnvironmentStatusFeedsTest
- **GIVEN** an environment staff have set active and linked to a client
- **WHEN** the inventory mapping runs again with ownership `inbound`
- **THEN** the update carries the version, apps and users, and no name, kind, source or status

