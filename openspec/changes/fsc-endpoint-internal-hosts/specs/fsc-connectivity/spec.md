# fsc-connectivity (delta)

## ADDED Requirements

### Requirement: An FSC endpoint on an internal address is refused

The REST FSC provider MUST NOT call an endpoint whose host is `localhost`, a loopback,
link-local, private or reserved address, a name under `.local`, `.localhost`, `.internal`,
`.test`, `.lan` or `.home`, or a name without a dot. An endpoint the directory names in its
answer that does so MUST be treated as no usable endpoint, and an endpoint in a resolution
passed to `call()` that does so MUST raise `FscConnectivityException` before any request is
sent. The host is judged as written; it is not resolved.

#### Scenario: a directory answer naming an internal host is refused
- GIVEN an FSC directory that answers a lookup with an https endpoint on a loopback, link-local or private address, such as `https://169.254.169.254/` or `https://localhost/brp`
- WHEN `resolveService()` is called for that organisation and service
- THEN an `FscConnectivityException` SHALL say the directory response carried no usable endpoint
- @e2e exclude covered by `tests/Unit/Service/Fsc/FscDirectoryClientTest.php::testResolveServiceRefusesAnEndpointThatIsNotHttps` (phpunit); backend behaviour with no browser surface

#### Scenario: a call to an internal host is refused before it is sent
- GIVEN a resolution whose endpoint is an https URL on such an address
- WHEN `call()` is invoked with it
- THEN an `FscConnectivityException` SHALL be raised
- AND no HTTP request SHALL have been sent
- @e2e exclude covered by `tests/Unit/Service/Fsc/FscDirectoryClientTest.php::testCallRefusesAnEndpointThatIsNotHttps` (phpunit); backend behaviour with no browser surface
