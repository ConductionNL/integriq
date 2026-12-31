# Sessionless credentials through OpenRegister's broker contracts

## Why
OpenRegister 2.2.0-beta.7 removed `OCA\OpenRegister\Service\Credential\SystemOperationCredentials`
(`verifyWebhookSignature`, `resolveForSystemOperation`) with no alias. integriq's
`SessionlessCredentials` feature-detected that class, so on beta.7 it failed closed: every
brokered webhook delivery was refused (issue-tracker, time-tracking, GitHub App and intake
webhooks through `WebhookConnection`) and every background `resolve()` answered null.

## What changes
- `SessionlessCredentials` checks a delivery with OpenRegister's public
  `CredentialBrokerHmacInterface::verifyHmac(HmacCheck)`: integriq sends the signed message and
  the claimed digest, the broker compares inside its guards, and only a boolean comes back.
- A background resolve uses `CredentialBrokerInjectionInterface::resolveInjectable()`.
- Both act as the credential object's owner (`CredentialOwner`), read from OpenRegister at call
  time: the identity is set where the credential is configured, never hard-coded. A missing,
  deleted or disabled owner refuses.
- Where a delivery carries its signature and what was signed is data
  (`WebhookSignatureProfile::SCHEMES`), mapped onto OpenRegister's HMAC secret selectors.
- Feature detection is by contract (`interface_exists`). Without the contracts a delivery answers
  401 and a resolve answers null, each logged once. The `SystemOperationCredentials` path is
  removed: OpenRegister 2.2.0-beta.6 is no longer a supported target.

## Impact
- Code: `lib/Service/SessionlessCredentials.php`, new `lib/Service/CredentialOwner.php` and
  `lib/Service/WebhookSignatureProfile.php`. Callers keep their API.
- Tests: the OpenRegister stubs gain the five beta.7 contract files, copied verbatim, so the stub
  drift test stays clean.
- Out of scope: moving OpenRegister's webhook receiver into integriq (a separate change).
