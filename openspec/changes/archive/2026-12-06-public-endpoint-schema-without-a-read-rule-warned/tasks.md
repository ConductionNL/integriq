# Tasks

- [x] 1 `lib/SetupCheck/PublicEndpointSchemaCheck.php`, registered in `SetupCheckRegistrar` after `ConsumerUserCheck`: success when every public `register/schema` endpoint's schema (or else its register) names a read rule, a warning naming each endpoint that reads under the default, a warning when the endpoints cannot be read.
  - Unit: `tests/Unit/SetupCheck/PublicEndpointSchemaCheckTest.php` 4 tests; `ApplicationRegistrationOrderTest` with the fixture updated.
- [x] 2 Strings in en and nl (`l10n/*.json`), `npm run l10n:build`; `npm run check:l10n-js` OK.
- [x] 3 Requirement REQ-011 synced into `openspec/specs/authorization-jwt/spec.md`.
