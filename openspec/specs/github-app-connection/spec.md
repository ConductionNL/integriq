# github-app-connection Specification

## Purpose

A GitHub App connection is one shared, tested and documented way for integriq to call GitHub as an App installation. Every GitHub consumer references it by id.

## Requirements

### Requirement: A GitHub App connection is one shared credential (REQ-GHA-001)

A GitHub App connection MUST be one inject-only credential in OpenRegister's credential broker holding the App id, the installation id, the App's private key (PEM) and, optionally, the webhook secret. A consumer MUST reference the connection by its credential id and MUST NOT hold a GitHub token of its own. integriq MUST mint installation tokens from the connection with an RS256 App JWT, keep them in memory only and renew them before they expire. A personal access token MUST be refused without being echoed.

#### Scenario: The issue-tracker sync uses the shared connection
@e2e exclude a server-side token exchange with no screen of its own; covered by PHPUnit (GitHubAppAuthTest, IssuePollRunnerTest)
- **GIVEN** an issue-tracker sync configuration whose `credentialId` names a GitHub App connection
- **WHEN** the poll job runs
- **THEN** it mints an installation token from that connection and calls GitHub with it, and the token is in no log, setting or answer

#### Scenario: A personal access token is refused
@e2e exclude a credential check with no screen of its own; covered by PHPUnit (GitHubAppConnectionTest)
- **GIVEN** a connection whose private key field holds a personal access token
- **WHEN** the connection is tested
- **THEN** the test fails at step `credential` and the answer does not contain the token

### Requirement: The connection test proves the App and its installation (REQ-GHA-002)

An administrator MUST be able to test a connection. The test MUST call `GET /app` and `GET /app/installations/{id}` with the App JWT and `GET /installation/repositories` with an installation token, and stop at the first call that fails. A passing test MUST show the App, the account it is installed on, the granted permissions, the webhook events, the repositories and whether a webhook secret is held. A failing test MUST name the step that failed. Neither answer may contain the key, a token or the webhook secret. The test MUST be admin only.

#### Scenario: A working connection shows the App, its permissions and its repositories
@e2e exclude a passing test needs a real GitHub App; covered by PHPUnit against recorded GitHub answers (GitHubAppConnectionTest) and the vitest render of the section (githubAppConnectionSettings.spec.js)
- **GIVEN** a connection whose App id, installation id and key belong together
- **WHEN** an administrator tests it
- **THEN** the answer shows the App `example-integriq` on `example-org`, permissions Issues write and Metadata read, and repositories `example-org/example-repo` and `example-org/other-repo`

#### Scenario: A failing step is named and no secret is shown
@e2e exclude a wrong installation id needs a real GitHub App; covered by PHPUnit against a recorded 404 (GitHubAppConnectionTest)
- **GIVEN** a connection with an installation id that is not the App's
- **WHEN** an administrator tests it
- **THEN** the answer is not ok, names step `installation`, and contains no key, token or secret

#### Scenario: The Connections tab names the failing step
- **GIVEN** a credential id that names no connection
- **WHEN** an administrator tests it in section GitHub App connection on the Connections tab
- **THEN** the section shows that the test failed at step `credential` and what to check

### Requirement: The connection shows what the App may do and warns about what a consumer lacks (REQ-GHA-003)

integriq MUST know, per consumer, the permissions and webhook events it needs (issue-tracker sync: Issues write, Metadata read; events `issues`, `issue_comment`, `label`). The connection test MUST warn, per consumer, about each permission the installation lacks or holds at too low a level, and each event it does not receive. A higher level MUST satisfy a lower one.

#### Scenario: A consumer that needs more than the App may do is warned about
@e2e exclude a partly granted installation needs a real GitHub App; covered by PHPUnit (GitHubAppConnectionTest) and the vitest render of the warning (githubAppConnectionSettings.spec.js)
- **GIVEN** an installation granted Issues read and only the `issues` event
- **WHEN** an administrator tests the connection
- **THEN** the answer warns that the issue-tracker sync needs Issues write and the events `issue_comment` and `label`

### Requirement: Setting up a GitHub App is documented step by step (REQ-GHA-004)

integriq's docs MUST describe creating the App in GitHub, the permissions and events per consumer, the webhook URL and secret, installing the App on chosen repositories, where each value goes in integriq, the connection test and rotating the key.

#### Scenario: An administrator sets up a connection from the docs alone
@e2e exclude documentation
- **GIVEN** the page "Connect GitHub with a GitHub App"
- **WHEN** an administrator follows it
- **THEN** every value integriq asks for has a step that says where in GitHub it comes from

### Requirement: An administrator creates the GitHub App with one click (REQ-GHA-005)
The Connections tab SHALL offer **Create GitHub App**: the administrator picks the owner (an
organisation slug or their personal account) and may edit the App name. integriq SHALL post a
manifest to GitHub whose permissions and events are those the consumers need, whose
`redirect_url`, `setup_url` and webhook URL are absolute integriq routes, and which is private.
When the instance URL is not publicly reachable the manifest SHALL carry no webhook and no events
(GitHub refuses a hook URL it cannot reach, even an inactive one) and the screen SHALL say that
webhooks need a public URL. Before anything is posted, integriq SHALL check that the credential
broker can store an App, and refuse without issuing a nonce when it cannot.

#### Scenario: The button posts a manifest built from the consumers
@e2e exclude the organisation path asks GitHub's owner lookup from the server first (REQ-GHA-009), which the test stack cannot make answer; the manifest post is tested for a personal owner (github-app-manifest-flow.spec.ts) and the organisation form URL by PHPUnit (GitHubAppManifestFlowTest)

- GIVEN an administrator on the Connections tab
- WHEN they enter an organisation and press Create GitHub App
- THEN integriq's own page posts a manifest to `https://github.com/organizations/<org>/settings/apps/new?state=<nonce>`
- AND the manifest asks for Issues read & write, Metadata read and events issues, issue_comment, label
- AND its redirect, setup and webhook URLs are integriq routes, never the instance root

#### Scenario: A local instance creates the App without a webhook
- GIVEN the instance URL is `http://localhost:8080`
- WHEN the manifest is built
- THEN it has neither `hook_attributes` nor `default_events` and the start answer says webhooks need a public URL

#### Scenario: A broker that cannot store an App is refused before GitHub
@e2e exclude needs an OpenRegister without the credential broker; covered by PHPUnit GitHubAppSyncWiringTest

- GIVEN OpenRegister's credential broker is missing or cannot mint
- WHEN the administrator presses Create GitHub App
- THEN no nonce is issued and the administrator is told to update OpenRegister

### Requirement: The manifest callbacks are integriq routes guarded by a one-hour nonce (REQ-GHA-006)
The callback SHALL check the nonce before anything else: it is bound to the administrator who
started, expires after one hour and is used once. On a valid nonce integriq SHALL exchange the
code, store the private key, webhook secret and client secret only in the credential broker, keep
the App id, slug and owner on the connection, and send the administrator to install the App. The
setup callback SHALL record the installation id and run the connection test. No secret is shown
or logged.

#### Scenario: A callback without a valid nonce is refused
- GIVEN a callback whose state is missing, expired or another administrator's
- WHEN it arrives
- THEN nothing is exchanged and the administrator sees why

#### Scenario: A valid callback stores the App in the broker
@e2e exclude needs a real GitHub App manifest code from GitHub; covered by PHPUnit GitHubAppManifestFlowTest against a recorded conversion answer

- GIVEN a valid nonce and GitHub's conversion answer
- WHEN the callback runs
- THEN one broker credential holds the key and webhook secret, app config holds only App id, slug, owner and credential id
- AND the administrator is sent to `https://github.com/apps/<slug>/installations/new`
- AND the `github-issues-webhook` consumer verifies deliveries with the App's webhook secret, keeping the account it already names
- AND the issue sync uses the new credential when it named none

#### Scenario: GitHub created the App but integriq could not store it
@e2e exclude needs a real GitHub App manifest code from GitHub; covered by PHPUnit GitHubAppManifestFlowTest

- GIVEN a valid callback and a credential broker that refuses the write
- WHEN the callback runs
- THEN the administrator sees the App's slug and the recovery path: generate a key and a webhook secret on GitHub, then connect it under "I already have an App"
- AND nothing is stored in app config

### Requirement: An existing App is connected by hand (REQ-GHA-007)
"I already have an App" SHALL take the App id, installation id, an optional webhook secret and a
`.pem` upload, store them as one broker credential and run the connection test.

#### Scenario: A manual connection is stored and tested
- GIVEN an App id, installation id and a private key file
- WHEN the administrator saves them
- THEN the broker holds one credential with them and the connection test runs against it

### Requirement: An administrator disconnects the GitHub App (REQ-GHA-010)
The GitHub App connection section SHALL offer "Disconnect" for a connected App, behind a confirm
dialog. Disconnecting SHALL delete the `github_app_connection` app config value, SHALL remove
`credentialId` from `issue_tracker_sync` when it names this connection's credential (a stale id
would leave a new App unwired), and SHALL remove the App credential through the OpenRegister broker.
When the broker refuses or cannot remove it, integriq SHALL still clear its own values and say so.
The answer SHALL tell the administrator to delete or uninstall the App on GitHub too, with a link to
the App's settings page when its slug is known. The route is admin only.

#### Scenario: Disconnect clears every step
- GIVEN a connected App whose credential the issue sync names
- WHEN the administrator confirms Disconnect
- THEN `github_app_connection` is gone, `issue_tracker_sync` no longer names the credential, the broker removed the credential
- AND the section links the App's settings page on GitHub

#### Scenario: A hand-picked sync credential is kept
- GIVEN an issue sync that names another credential
- WHEN the administrator disconnects the App
- THEN `issue_tracker_sync.credentialId` is unchanged

#### Scenario: The broker refuses
- GIVEN a broker that refuses to remove the credential, or cannot
- WHEN the administrator disconnects the App
- THEN integriq's own values are cleared and the section says the credential stayed in the vault

### Requirement: Background jobs and the webhook use the App credential without a session (REQ-GHA-008)
With no user session (the poll and write-back jobs, the public webhook route), integriq SHALL read
the App credential and verify GitHub's signature through OpenRegister's system-operation credential
API, acting as the credential's owner or organisation. The webhook secret SHALL stay in the broker:
the `github-issues-webhook` consumer names the credential, never the secret. When OpenRegister lacks
the API, integriq SHALL keep today's path and log why.

#### Scenario: The poll job reads a personal App credential with no session
- GIVEN a personal App credential owned by the administrator and no user session
- WHEN a background job reads the connection
- THEN integriq resolves it inside a system operation through OpenRegister, not through the session path
- @e2e exclude covered by `tests/Unit/Service/GitHubApp/GitHubAppSessionlessTest.php::testABackgroundReadWithNoSessionResolvesThroughOpenRegister` (phpunit); a read with no user session calls resolveForSystemOperation and never the session path

#### Scenario: A delivery signed with the App's webhook secret is accepted
- GIVEN the webhook consumer names the App credential and GitHub signs a delivery with the App's webhook secret
- WHEN the delivery arrives
- THEN OpenRegister verifies X-Hub-Signature-256 and integriq accepts it; a wrong signature answers 401
- AND no secret appears in a log line
- @e2e exclude covered by `tests/Unit/Service/GitHubApp/GitHubAppSessionlessTest.php::testOpenRegisterVerifiesTheGitHubSignature` (phpunit); a correctly signed delivery verifies through OpenRegister, a wrong signature is false, and the logger is never called

#### Scenario: Without the OpenRegister API nothing changes
- GIVEN an OpenRegister without the sessionless credential API
- WHEN a background job reads the connection or the conversion wires the webhook
- THEN the session path is used, the reason is logged, and the consumer keeps the secret as before
- @e2e exclude covered by `tests/Unit/Service/GitHubApp/GitHubAppSessionlessTest.php::testWithoutTheApiTheSessionPathIsUsedAndTheReasonLogged` (phpunit); without the sessionless API the session path answers and one warning names the reason

### Requirement: An organisation owner is checked before the browser leaves (REQ-GHA-009)
When the administrator names an organisation as the App's owner, integriq SHALL ask the provider's
public owner lookup whether that name is an organisation before it sends the browser to the
provider. The lookup is configuration (`ownerCheck` in the source's registration: a URL template over
`organization`, the field, the value an organisation carries, and the provider's label); a
registration without it behaves as before. The check SHALL fail closed: a timeout, a rate limit or a
server error refuses the start. The refusal SHALL be shown under the Organisation field with the
typed name kept.

#### Scenario: A personal account named as the organisation is refused
- GIVEN the administrator chooses "A GitHub organisation" and types a name that is a personal account
- WHEN they press Create GitHub App
- THEN integriq refuses before the browser goes to GitHub, saying the name is a personal account and not an organisation
- AND the Organisation field keeps the typed name and shows the refusal under it

#### Scenario: An organisation that does not exist is refused
- GIVEN the typed organisation does not exist at the provider
- WHEN the start runs
- THEN integriq refuses with "No organisation called <name> exists."

#### Scenario: The lookup cannot be made
- GIVEN the provider's lookup times out, is rate-limited or answers a server error
- WHEN the start runs
- THEN integriq refuses and asks to try again; the browser does not go to the provider

#### Scenario: A personal owner and a registration without a check are not looked up
- GIVEN the administrator chooses their personal account, or the registration has no `ownerCheck`
- WHEN the start runs
- THEN no lookup is made and the browser goes to the provider as before
