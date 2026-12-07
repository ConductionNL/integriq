# Tasks

- [x] 1 Read every `#[PublicPage]` route of integriq (40 controllers) against the RBAC-checked OpenRegister calls it reaches; list the anonymous ones on schemas without a rule (proposal).
- [x] 2 `NotificatiesSubscriberService::findAbonnement`, `EndpointService::resolveProductForEndpoint`, `rewriteExternalReferences`, `findGetEndpointFor`, every `saveObject` in `EudiCredentialOfferService` and `EudiStatusListService` pass `_rbac: false, _multitenancy: false`.
  - Unit: `tests/Unit/Security/AnonymousProtocolPathsActWithAppAuthorityTest.php` 15 cases, all 15 fail on development 8d1b6fc; the EUDI, notificaties and endpoint suites stay green.
- [x] 3 Requirement REQ-010 synced into `openspec/specs/authorization-jwt/spec.md`.
