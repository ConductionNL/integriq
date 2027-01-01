# Delta for mtls-client-certificate-transport

## ADDED Requirements

### Requirement: Every mTLS request passes the egress check (REQ-006)

`MtlsTransportService::request()` SHALL check the URL against the egress rules before it materialises any certificate material, and SHALL NOT send a request to a URL the rules refuse. A refusal SHALL be the `EgressRefusedException` the HTTP clients raise.

#### Scenario: An mTLS request to a refused host is not sent

- GIVEN an endpoint whose host is not allowed by the egress rules
- WHEN a client sends a request to it through `MtlsTransportService::request()`
- THEN the request is not sent, and the caller gets the same typed refusal the HTTP clients give
@e2e exclude covered by tests/Unit/Service/Mtls/MtlsTransportServiceTest.php::testARefusedHostIsNotSentAndNoCertificateIsMaterialised (phpunit), a transport rule with no rendered surface; the test asserts the guard's refusal reaches the caller, the client sends nothing and no certificate file is written

#### Scenario: An mTLS request to an allowed host is sent as before

- GIVEN an endpoint whose host is allowed
- WHEN the request is sent
- THEN the certificate is attached and the response comes back as today
@e2e exclude covered by tests/Unit/Service/Mtls/MtlsTransportServiceTest.php::testAnAllowedHostIsCheckedOnceAndSentWithTheCertificate (phpunit), a transport rule with no rendered surface; the test asserts the URL is checked once and the request carries the `cert` and `ssl_key` options

#### Scenario: The psalm baseline entry is gone

- GIVEN `psalm-baseline.xml` lists a TaintedSSRF entry for `MtlsTransportService.php`
- WHEN this story is done
- THEN the entry is removed and a full psalm run reports no errors
@e2e exclude a static-analysis result, not behaviour; the URL passes through `allowedUrl()`, marked `@psalm-taint-escape ssrf`
