# Tasks: signed-jwt-exchange-authentication

- [x] 1. `Service/Authentication/SignedJwtExchange`: sign, exchange, read token and expiry, hold until the margin (REQ-SJA-001). Test: `tests/Unit/Service/Authentication/SignedJwtExchangeTest.php` with a generated key pair.
- [x] 2. `AuthenticationService::fetchSignedJwtExchangeToken()` with the token URL guard and the sandboxed Twig, plus the Twig function `signedJwtExchangeToken(source)` (REQ-SJA-001). Test: the same file.
- [x] 3. Docs: the signed JWT exchange section in `docs/features/sources.md`.
