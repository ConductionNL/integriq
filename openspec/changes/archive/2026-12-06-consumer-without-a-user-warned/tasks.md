# Tasks

- [x] 1 `lib/SetupCheck/ConsumerUserCheck.php`, registered in `SetupCheckRegistrar`: success when every consumer acts as an enabled user (or there are none), a warning naming each consumer without one, a warning when the consumers cannot be read.
  - Unit: `tests/Unit/SetupCheck/ConsumerUserCheckTest.php` 4 tests.
- [x] 2 Strings in en and nl (`l10n/*.json`), `npm run l10n:build`; `npm run test:l10n` OK.
- [x] 3 Requirement REQ-009 synced into `openspec/specs/authorization-jwt/spec.md`.
- [x] 4 Live on Nextcloud 34.0.6 + PostgreSQL 16.16 (OpenRegister main 8530699a, dossiq development, this branch): after install `occ setupchecks` warned naming the four seeded example consumers (three without a user, "Example developer application" with `developer1`, unknown on this instance); after linking "Partner Portal" to the enabled user `portal-bot` it named the other three only.
  - Finding: integriq's own example consumers ship without a user, so a fresh install shows this warning until an administrator links users or removes the examples. Left as is: the examples are meant to be edited.
