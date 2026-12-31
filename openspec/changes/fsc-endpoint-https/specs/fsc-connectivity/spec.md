# fsc-connectivity (delta)

## ADDED Requirements

### Requirement: An FSC endpoint is called only when it is an https URL without credentials

The REST FSC provider MUST call a service endpoint only when it is an https URL with a
host and without a user or password. An endpoint the directory names in its answer that
does not meet this MUST be treated as no usable endpoint: `resolveService()` raises
`FscConnectivityException` and returns no resolution. An endpoint in a resolution passed
to `call()` that does not meet this MUST raise `FscConnectivityException` before any
request is sent.

#### Scenario: a directory answer with a plain-http endpoint is refused
- GIVEN an FSC directory that answers a lookup with endpoint `http://outway.example.nl/brp`
- WHEN `resolveService()` is called for that organisation and service
- THEN an `FscConnectivityException` SHALL say the directory response carried no usable endpoint
- @e2e exclude covered by `tests/Unit/Service/Fsc/FscDirectoryClientTest.php::testResolveServiceRefusesAnEndpointThatIsNotHttps` (phpunit); backend behaviour with no browser surface

#### Scenario: a call to a non-https endpoint is refused before it is sent
- GIVEN a resolution whose endpoint is `http://outway.example.nl/brp`, `file:///etc/passwd` or `https://user:secret@outway.example.nl/brp`
- WHEN `call()` is invoked with it
- THEN an `FscConnectivityException` SHALL be raised
- AND no HTTP request SHALL have been sent
- @e2e exclude covered by `tests/Unit/Service/Fsc/FscDirectoryClientTest.php::testCallRefusesAnEndpointThatIsNotHttps` (phpunit); backend behaviour with no browser surface
