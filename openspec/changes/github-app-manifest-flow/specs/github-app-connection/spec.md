# Delta: github-app-connection

## ADDED Requirements

### Requirement: An administrator creates the GitHub App with one click (REQ-GHA-005)
The Connections tab SHALL offer **Create GitHub App**: the administrator picks the owner (an
organisation slug or their personal account) and may edit the App name. integriq SHALL post a
manifest to GitHub whose permissions and events are those the consumers need, whose
`redirect_url`, `setup_url` and webhook URL are absolute integriq routes, and which is private.
When the instance URL is not publicly reachable the webhook SHALL be created inactive and the
screen SHALL say that webhooks need a public URL.

#### Scenario: The button posts a manifest built from the consumers
- GIVEN an administrator on the Connections tab
- WHEN they enter an organisation and press Create GitHub App
- THEN integriq's own page posts a manifest to `https://github.com/organizations/<org>/settings/apps/new?state=<nonce>`
- AND the manifest asks for Issues read & write, Metadata read and events issues, issue_comment, label
- AND its redirect, setup and webhook URLs are integriq routes, never the instance root

#### Scenario: A local instance creates the App without an active webhook
- GIVEN the instance URL is `http://localhost:8080`
- WHEN the manifest is built
- THEN `hook_attributes.active` is false and the start answer says webhooks need a public URL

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

### Requirement: An existing App is connected by hand (REQ-GHA-007)
"I already have an App" SHALL take the App id, installation id, an optional webhook secret and a
`.pem` upload, store them as one broker credential and run the connection test.

#### Scenario: A manual connection is stored and tested
- GIVEN an App id, installation id and a private key file
- WHEN the administrator saves them
- THEN the broker holds one credential with them and the connection test runs against it
