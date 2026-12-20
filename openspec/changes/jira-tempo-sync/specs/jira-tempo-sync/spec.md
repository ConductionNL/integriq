## ADDED Requirements

### Requirement: integriq ships Jira Cloud and Tempo Cloud source templates (REQ-JTS-001)

integriq MUST seed a `jira-cloud` and a `tempo-cloud` source template, both disabled. Neither MAY hold a token, site URL, e-mail address or other value of any organisation. `jira-cloud` MUST authenticate with HTTP Basic from `configuration.authentication.username` and a broker credential of provider `generic-basic`; `tempo-cloud` MUST send `Authorization: Bearer` from a broker credential of provider `generic-bearer`.

#### Scenario: The templates hold no secret
@e2e exclude seed data with no screen of its own; covered by the fragment PHPUnit
- **GIVEN** a fresh install
- **WHEN** the register.d fragments are imported
- **THEN** the sources `jira-cloud` and `tempo-cloud` exist with `isEnabled` false
- **AND** each names its credential by a `credentialRef` placeholder and carries no token value

#### Scenario: An administrator connects Jira
@e2e exclude a server-side call against a third-party API; covered by the fragment PHPUnit and the brokered-call PHPUnit (REQ-SBC-001)
- **GIVEN** a credential `jira-cloud-api-token` of provider `generic-basic` with `allowedApps` integriq
- **WHEN** an administrator sets the site URL and e-mail address on `jira-cloud` and enables it
- **THEN** a call sends `Authorization: Basic` built from the e-mail address and the resolved token
- **AND** the token appears in no source, call log or log line

### Requirement: The Jira probe passes only on a real account (REQ-JTS-002)

The `jira-cloud` probe MUST call `/rest/api/3/myself` and MUST read the credential as accepted only when the answer is 200 with an `accountId` in the body. An expired Jira token answers 404 and empty searches, not 401.

#### Scenario: An expired token fails the probe
@e2e exclude a server-side probe; covered by PHPUnit with recorded answers
- **GIVEN** a `jira-cloud` source whose token has expired
- **WHEN** the probe runs
- **THEN** the probe reads "credential not accepted" and no synchronisation run starts

### Requirement: Ids are identical to the Python importer's (REQ-JTS-003)

Every object the sync writes MUST carry `@self.id` = UUIDv5 in the URL namespace over `jira:<kind>:<id>`, with the kinds and identifiers of jira-migration `importer/transform.py`.

#### Scenario: A live run converges with the historical load
@e2e exclude a data rule; covered by PHPUnit against ids computed by the Python importer
- **GIVEN** issue id 10001 loaded by the importer
- **WHEN** the sync maps the same issue
- **THEN** the case id is `26f13e2f-94e1-53b4-888d-be396dea63c6`, the importer's id, and the case is updated, not duplicated

### Requirement: The sync is incremental, read-only and idempotent (REQ-JTS-004)

The Jira synchronisations MUST select by `updated >= <cursor>` through `/rest/api/3/search/jql` with `nextPageToken`, and the Tempo synchronisations by `updatedFrom`. They MUST run every 15 minutes, MUST honour `Retry-After`, MUST NOT write to Jira or Tempo, and MUST log counts only. A second run over unchanged data MUST change nothing.

#### Scenario: A second run changes nothing
@e2e exclude a background job; covered by Newman against recorded fixtures
- **GIVEN** a completed run against the fixtures
- **WHEN** the same run repeats
- **THEN** every object is skipped as unchanged and the cursor stays where it was

#### Scenario: An issue deleted in Jira is kept
@e2e exclude a background job; covered by PHPUnit
- **GIVEN** a case synced from an issue that Jira no longer lists
- **WHEN** the reconcile runs
- **THEN** the case keeps its data and gets the status `removed-in-jira`
