# Delta: github-app-connection

## ADDED Requirements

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

#### Scenario: A delivery signed with the App's webhook secret is accepted
- GIVEN the webhook consumer names the App credential and GitHub signs a delivery with the App's webhook secret
- WHEN the delivery arrives
- THEN OpenRegister verifies X-Hub-Signature-256 and integriq accepts it; a wrong signature answers 401
- AND no secret appears in a log line

#### Scenario: Without the OpenRegister API nothing changes
- GIVEN an OpenRegister without the sessionless credential API
- WHEN a background job reads the connection or the conversion wires the webhook
- THEN the session path is used, the reason is logged, and the consumer keeps the secret as before
