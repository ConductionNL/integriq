# github-app-connection Specification

## Purpose

A GitHub App connection is one shared, tested and documented way for integriq to call GitHub as an App installation. Every GitHub consumer references it by id.

## ADDED Requirements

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
