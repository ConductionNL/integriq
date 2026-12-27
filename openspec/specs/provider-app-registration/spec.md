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
