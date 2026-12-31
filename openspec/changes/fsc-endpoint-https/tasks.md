# Tasks: fsc-endpoint-https

- [x] `FscDirectoryClient::isHttpsEndpoint()`: https scheme, a host, no user or password.
- [x] `entryEndpoint()` and `requireEndpoint()` refuse any other endpoint and carry `@psalm-taint-escape ssrf`.
- [x] Unit tests: plain http, `file://`, no scheme, credentials and no host, for `resolveService()` and `call()`.
- [x] The `FscDirectoryClient` and `MtlsTransportService` entries leave `psalm-baseline.xml`; psalm with and without taint analysis is clean.
