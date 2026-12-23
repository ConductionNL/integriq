## ADDED Requirements

### Requirement: A provider app is registered from configuration (REQ-GHA-010)

integriq MUST register a provider app from a source of type `appRegistration` whose `configuration.registration` holds the manifest template, create URL, conversion request, credential field map and install step. Two generic routes MUST drive it for any such source: start (auto-POST of the manifest with a one-hour nonce) and callback (code exchange, credential mint, install redirect, install callback writing the configured field). GitHub MUST ship as the `github-app` template. No class MAY be named after GitHub.

#### Scenario: A GitHub App is created and installed
@e2e exclude needs github.com; covered by Newman against a fake provider
- **GIVEN** the `github-app` template
- **WHEN** an admin starts the registration, GitHub calls back with a code and later with an installation id
- **THEN** one broker credential holds appId, privateKeyPem, webhookSecret and installationId, and the source probe steps pass

#### Scenario: A stale nonce is refused
@e2e exclude covered by PHPUnit
- **GIVEN** a nonce older than one hour
- **WHEN** the callback arrives
- **THEN** no conversion call is made and the admin sees why
