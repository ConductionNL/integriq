## ADDED Requirements

### Requirement: Sessionless credential use goes through OpenRegister's public broker contracts

Without a user session, integriq MUST check a webhook signature through OpenRegister's
`CredentialBrokerHmacInterface` and resolve an inject-only secret through
`CredentialBrokerInjectionInterface`, never through an internal OpenRegister class. Both uses MUST
act as the credential object's owner, read from OpenRegister at call time. A missing, deleted or
disabled owner, or an OpenRegister without the contracts, MUST refuse: a delivery answers 401 and a
resolve answers null, each logged without the secret.

#### Scenario: A signed delivery is checked by the broker as the credential's owner
@e2e exclude a server-to-server delivery with no screen; covered by PHPUnit (SessionlessWebhookCredentialsTest, GitHubAppSessionlessTest)
- **GIVEN** a webhook setting names a credential that allows integriq and is owned by an enabled user
- **WHEN** a delivery arrives signed with that credential's secret
- **THEN** integriq sends the signed message and the claimed digest to `verifyHmac()` as the owner
- **AND** the delivery is handled, and the secret never reaches integriq

#### Scenario: A credential without a usable owner refuses
@e2e exclude a server-to-server delivery with no screen; covered by PHPUnit (CredentialOwnerTest, SessionlessWebhookCredentialsTest)
- **GIVEN** the credential has no owner, or its owner is deleted or disabled
- **WHEN** a delivery arrives or a background job resolves the credential
- **THEN** the broker is not asked, the delivery is refused and the resolve answers null

#### Scenario: An OpenRegister without the contracts refuses
@e2e exclude a server-to-server delivery with no screen; covered by PHPUnit (SessionlessWebhookCredentialsTest, GitHubAppSessionlessTest)
- **GIVEN** OpenRegister does not offer `CredentialBrokerHmacInterface` or `CredentialBrokerInjectionInterface`
- **WHEN** a delivery arrives or a background job resolves a credential
- **THEN** the delivery answers 401 and the resolve answers null, each logged once
