# environment-status-sources (delta)

## ADDED Requirements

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
