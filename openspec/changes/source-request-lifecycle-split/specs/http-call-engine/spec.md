## ADDED Requirements

### Requirement: Only a source's request options reach a call (REQ-SRL-001)

A source's `configuration` holds request options and lifecycle settings. A request option is a
top-level key whose name, or for a dotted key its first segment, is a Guzzle request option or
one of the call engine's call settings (`authentication`, `location`, `createMethod`,
`updateMethod`, `destroyMethod`, `listMethod`, `readMethod`, `preRequest`, `postRequest`,
`logFields`, `retryPolicy`, `pagination`), and every key under `configuration.request`. Every
other key is a lifecycle setting. The call engine MUST merge, render and log only request
options, and MUST NOT name a lifecycle setting to keep it out of a call. A key under `request`
MUST win over the same top-level key. `authentication` and `location` MUST be read from the top
of the configuration only.

#### Scenario: A webhook template never reaches a call
@e2e exclude covered by PHPUnit against a real CallService with a captured Guzzle client
- **GIVEN** a source whose configuration holds `headers`, `webhook`, `registration`, `probeSteps`, `pace` and `paging`
- **WHEN** the source is called
- **THEN** the request carries the headers and none of the other five, and the webhook template is not rendered

#### Scenario: A request option under request is sent
@e2e exclude covered by PHPUnit
- **GIVEN** a source with `headers.Accept: text/plain` at the top and `request.headers.Accept: application/json`
- **WHEN** the source is called
- **THEN** the request is sent with `Accept: application/json`, and a `request.listMethod` override sets the method

### Requirement: A repair step keeps every existing source sending what it sent (REQ-SRL-002)

On upgrade, a repair step MUST copy every top-level key of a source's configuration that is
neither a declared request option nor a known lifecycle setting into `configuration.request`,
keep the top-level key, leave a key `request` already holds alone and leave a scalar `request`
alone. It MUST read the source raw, so write-only values survive the save, MUST log key names
only, never values, and MUST run once: it sets a marker only when every source was handled, so a
failure is retried on the next upgrade.

#### Scenario: An undeclared option stays in the request
@e2e exclude covered by PHPUnit
- **GIVEN** a source whose configuration holds `customHandlerOption` and `webhook`
- **WHEN** the repair step runs
- **THEN** `configuration.request.customHandlerOption` is set, `webhook` stays where it was, and the request options after the step equal the keys merged before the split
