# Tasks: mtls-egress-check

- [x] 1. Inject `EgressGuardInterface` into `MtlsTransportService` and check the URL before materialising the certificate
- [x] 2. Use the URL the check allowed as the taint escape (`allowedUrl()`, `@psalm-taint-escape ssrf`)
- [x] 3. Remove the baseline entry (`psalm-baseline.xml` has no entry for `MtlsTransportService.php` on main)
- [x] 4. Tests and spec delta
