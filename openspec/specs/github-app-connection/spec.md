# github-app-connection Specification

## Purpose

integriq calls GitHub as one GitHub App installation, connected in one way: the provider app registration (provider-app-registration, REQ-PAR) of the `github-app` source. The App's credential belongs to an OpenRegister organisation, so the sync service account and the flows can use it, and the `github-api` source switches to the App once it is installed.

## Requirements

### Requirement: A GitHub App connection is one organisation credential (REQ-GHA-001)

A GitHub App connection MUST be one inject-only credential in OpenRegister's credential broker holding the App id, the installation id, the App's private key (PEM) and, optionally, the webhook secret and client credentials. It MUST be minted at OpenRegister scope `organisation`, never `personal`. The `github-app` source MUST reference it from `configuration.authentication.credential`, and integriq MUST mint installation tokens from it with an RS256 App JWT, keep them in memory only and renew them before they expire. A personal access token MUST be refused as the App's key without being echoed.

#### Scenario: The github-app source signs with the organisation credential
@e2e exclude a server-side token exchange with no screen of its own; covered by PHPUnit (AppRegistrationTest::testTheTemplateMintsTokensLikeTheTokenProvider, AppRegistrationCredentialsTest::testTheCredentialIsMintedForTheOrganisation)
- **GIVEN** a registered and installed GitHub App
- **WHEN** a flow calls GitHub through the `github-app` source
- **THEN** the source hydrates its credential reference, signs an App JWT with the private key and exchanges it for an installation token, and the token is in no log, setting or answer

#### Scenario: A personal access token is refused
@e2e exclude a credential check with no screen of its own; covered by PHPUnit (SignedJwtExchange rejectKeyPrefixes)
- **GIVEN** a connection whose private key field holds a personal access token
- **WHEN** the source signs its App JWT
- **THEN** the call is refused and the answer does not contain the token

### Requirement: The GitHub App is connected through the github-app source's registration (REQ-GHA-011)

There MUST be one way to create and connect the GitHub App: the provider app registration of the `github-app` source. The Connections tab of the admin settings MUST carry a "GitHub App" section that finds the `github-app` source and drives its registration (`POST /api/sources/{id}/app-registration/start`), its manual connection and its disconnect; when the source does not exist the section MUST say to import the `github-app` configuration package. The registration callback MUST return to the Connections tab with its outcome in the query, and the section MUST show it. A completed registration MUST leave `configuration.registration.state` on the source with the credential id, the scope, the App's public facts and, once installed, `installed: true`, so that the `github-api` source's `preferSource` rule (`whenSet: registration.state.installed`) switches to `github-app`. integriq MUST NOT carry a GitHub-specific creation flow, connection screen or `github_app_connection` app config key: a repair step MUST remove that key, and the personal credential it names, on upgrade.

#### Scenario: Register app on the Connections tab posts the github-app manifest to GitHub
@e2e tests/e2e/source-app-registration.spec.ts
- **GIVEN** the `github-app` source exists
- **WHEN** the administrator opens Settings, Integriq, Connections, section GitHub App, and presses "Register app"
- **THEN** the browser posts the `github-app` template's manifest to GitHub, with the callback on that source's registration routes

#### Scenario: A refused callback comes back to the Connections tab with the reason
@e2e tests/e2e/source-app-registration.spec.ts
- **GIVEN** a registration callback that integriq refuses
- **WHEN** the browser returns
- **THEN** it lands on the Connections tab and the GitHub App section shows the reason

#### Scenario: Without the github-app source the section says what to import
@e2e exclude the e2e stack always carries the source after seeding; covered by Vitest (githubAppSettings.spec.js)
- **GIVEN** no source with slug `github-app`
- **WHEN** the administrator opens the GitHub App section
- **THEN** it says to import the `github-app` configuration package and offers no registration

#### Scenario: An installed App switches the GitHub API source
@e2e exclude needs github.com to create and install an App; covered by PHPUnit (AppRegistrationTest::testARegisteredAndInstalledAppSwitchesTheGitHubApiSource)
- **GIVEN** the administrator registered the App and installed it
- **WHEN** the `github-app` source is read
- **THEN** `registration.state` holds the credential id, scope `organisation`, the facts and `installed: true`, its authentication references the credential, and `github-api` prefers `github-app`

#### Scenario: The retired connection key is removed on upgrade
@e2e exclude a repair step with no screen; covered by PHPUnit (RemoveGitHubAppConnectionKeyTest)
- **GIVEN** an instance that still holds the app config key `github_app_connection`
- **WHEN** integriq upgrades
- **THEN** the key is removed and the personal credential it named is forgotten; a broker refusal is reported and the key still goes

### Requirement: Setting up a GitHub App is documented step by step (REQ-GHA-004)

integriq's docs MUST describe the one way to create, install, connect by hand and disconnect the GitHub App from the Connections tab, which organisation its credential belongs to, and the permissions and events the GitHub issues sync needs.

#### Scenario: An administrator sets up a connection from the docs alone
@e2e exclude documentation
- **GIVEN** the page "Connect GitHub with a GitHub App"
- **WHEN** an administrator follows it
- **THEN** every step names where in integriq or GitHub it happens

### Requirement: Background use reads the organisation credential (REQ-GHA-008)

Flows that run as the sync service account `integriq-sync`, and background calls without a session, MUST be able to read the App credential through OpenRegister's broker. Because the credential is organisation-scoped, the broker admits a session user that is a member of the credential's organisation, and a sessionless caller acting for an enabled member of it. The registration MUST therefore make `integriq-sync` a member of the credential's organisation; a failure to do so MUST be logged and MUST NOT stop the registration.

#### Scenario: The sync service account joins the credential's organisation
@e2e exclude no screen; covered by PHPUnit (AppRegistrationOrganisationTest)
- **GIVEN** the `integriq-sync` account exists
- **WHEN** a GitHub App is registered or connected by hand
- **THEN** `integriq-sync` is a member of the organisation the credential was minted for

### Requirement: An organisation owner is checked before the browser leaves (REQ-GHA-009)
When the administrator names an organisation as the App's owner, integriq SHALL ask the provider's
public owner lookup whether that name is an organisation before it sends the browser to the
provider. The lookup is configuration (`ownerCheck` in the source's registration: a URL template over
`organization`, the field, the value an organisation carries, and the provider's label); a
registration without it behaves as before. The check SHALL fail closed: a timeout, a rate limit or a
server error refuses the start.

#### Scenario: A personal account named as the organisation is refused
@e2e exclude needs api.github.com's owner lookup; covered by PHPUnit (OwnerCheckTest, AppRegistrationTest::testTheShippedRegistrationChecksTheOwnerBeforeTheBrowserLeaves)
- GIVEN the administrator chooses "An organisation" and types a name that is a personal account
- WHEN they press Register app
- THEN integriq refuses before the browser goes to GitHub, saying the name is a personal account and not an organisation

#### Scenario: An organisation that does not exist is refused
@e2e exclude needs api.github.com's owner lookup; covered by PHPUnit (OwnerCheckTest)
- GIVEN the typed organisation does not exist at the provider
- WHEN the start runs
- THEN integriq refuses with "No organisation called <name> exists."

#### Scenario: The lookup cannot be made
@e2e exclude needs api.github.com's owner lookup; covered by PHPUnit (OwnerCheckTest)
- GIVEN the provider's lookup times out, is rate-limited or answers a server error
- WHEN the start runs
- THEN integriq refuses and asks to try again; the browser does not go to the provider

#### Scenario: A personal owner and a registration without a check are not looked up
@e2e exclude covered by PHPUnit (AppRegistrationTest::testARegistrationWithoutOwnerCheckSkipsTheLookup)
- GIVEN the administrator chooses their personal account, or the registration has no `ownerCheck`
- WHEN the start runs
- THEN no lookup is made and the browser goes to the provider as before
