# provider-app-registration Specification

## Purpose
Integriq registers a provider app (for example a GitHub App) from configuration: a manifest start, a callback that exchanges the code for a credential, and an install redirect, without per-provider code.

## Requirements

### Requirement: A provider app is registered from configuration (REQ-PAR-001)

integriq MUST register a provider app from a source whose `configuration.registration` holds the
manifest template, the create addresses, the conversion request, the credential field map and the
install step. `POST /api/sources/{id}/app-registration/start` MUST answer a page that posts the
rendered manifest to the provider, with a nonce bound to the administrator and the source and valid
for one hour. `GET /api/sources/{id}/app-registration/callback` MUST, with `code` and `state`, check the
nonce before any call, exchange the code, mint one broker credential from the mapped answer fields,
reference it at `credential.writeTo`, keep the public `facts` and send the browser to the install
address; and, with the install parameter, write its value into `install.credentialField` of that
credential. No secret MAY be returned, logged or written to the source. GitHub MUST ship as the
`github-app` template. No class MAY be named after a provider.

#### Scenario: A GitHub App is created and installed
@e2e exclude needs github.com; covered by PHPUnit against a fake provider
- **GIVEN** the `github-app` template
- **WHEN** an administrator starts the registration, GitHub calls back with a code and later with an installation id
- **THEN** one broker credential holds appId, privateKeyPem, webhookSecret and installationId, and the source references it

#### Scenario: A stale nonce is refused
@e2e exclude covered by PHPUnit
- **GIVEN** a nonce older than one hour
- **WHEN** the callback arrives
- **THEN** no conversion call is made and the administrator is sent back with the reason

### Requirement: A registered app credential belongs to an organisation (REQ-PAR-002)

The broker credential a registration mints, from the provider's answer or from a hand-made app's
fields, MUST be minted at OpenRegister scope `organisation`, owned by the administrator and allowed
for integriq only. Its organisation MUST be the source's own OpenRegister organisation, or the
administrator's active organisation when the source carries none; with neither, the registration
MUST be refused before anything is stored. The registration MUST make the sync service account
`integriq-sync` a member of that organisation when the account exists, logging and not failing when
it cannot. `registration.state` MUST record `scope: organisation`, and disconnecting MUST forget the
credential at the scope the state records (`personal` for a state stored before this requirement).
Integriq keeps one registration flow per provider: no provider-specific flow MAY mint a second
credential for the same app.

#### Scenario: The credential is minted for the source's organisation
@e2e exclude no screen shows a credential's scope; covered by PHPUnit (AppRegistrationOrganisationTest, AppRegistrationCredentialsTest::testTheCredentialIsMintedForTheOrganisation)
- **GIVEN** a source that belongs to an OpenRegister organisation
- **WHEN** the registration mints the app credential
- **THEN** the broker stores it at scope `organisation` for that organisation, and `integriq-sync` is a member of it

#### Scenario: Without any organisation the registration is refused
@e2e exclude the e2e administrator always has an active organisation; covered by PHPUnit (AppRegistrationOrganisationTest::testWithoutAnyOrganisationTheRegistrationIsRefused)
- **GIVEN** a source without an organisation and an administrator without an active organisation
- **WHEN** the registration would mint the credential
- **THEN** nothing is minted and the administrator is told to choose an active organisation

#### Scenario: Disconnect forgets the credential at its scope
@e2e exclude no screen shows the broker; covered by PHPUnit (AppRegistrationDisconnectTest)
- **GIVEN** a source whose `registration.state` records a credential and its scope
- **WHEN** the administrator disconnects the app
- **THEN** the broker forgets the credential at that scope, and `registration.state` and the credential reference are cleared
