## ADDED Requirements

### Requirement: A refused registration explains itself from configuration

A source's `webhook.registration.refusals` MAY map an HTTP status to an explanation. When the provider refuses a create with that status, the registration SHALL answer `register-failed` with that explanation as its error. Other statuses SHALL keep the source's own error.

#### Scenario: the token may not manage the organisation's webhooks
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testARefusalTheConfigurationExplainsAnswersWithIt` (phpunit)
- **GIVEN** a source whose registration explains status 403
- **WHEN** the provider answers the create with 403
- **THEN** the registration SHALL answer `register-failed` with the package's explanation
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testARefusalTheConfigurationExplainsAnswersWithIt` (phpunit); a configured explanation answers register-failed

#### Scenario: a status the package does not explain
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testARefusalWithoutAnExplanationKeepsTheSourcesError` (phpunit)
- **GIVEN** a source whose registration explains only status 403
- **WHEN** the provider answers the create with 500
- **THEN** the error SHALL be the source's own error
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testARefusalWithoutAnExplanationKeepsTheSourcesError` (phpunit); an unexplained status keeps the source's error

### Requirement: A registration with an empty required variable is refused

A source's `webhook.registration.requires` MAY list variable names. When one of them is empty after the caller's variables are applied, the registration SHALL send nothing and SHALL answer `missing-variable`, naming the variable.

#### Scenario: no project list
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testAnEmptyRequiredVariableIsRefusedBeforeAnyCall` (phpunit)
- **GIVEN** a source that requires `projects` with an empty project list
- **WHEN** its webhook is ensured
- **THEN** no request SHALL reach the provider
- **AND** the answer SHALL be `missing-variable` naming `variables.projects`
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testAnEmptyRequiredVariableIsRefusedBeforeAnyCall` (phpunit); missing-variable, nothing sent

#### Scenario: the caller supplies the projects
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testARequiredVariableFromTheCallerRegisters` (phpunit)
- **GIVEN** the same source
- **WHEN** its webhook is ensured with the variable `projects` set to `["ALPHA"]`
- **THEN** the create SHALL be sent with the filter `project in (ALPHA)`
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testARequiredVariableFromTheCallerRegisters` (phpunit); the caller's variable renders into the create

### Requirement: A project filter quotes its keys and is left out without projects

A package that filters a provider's hook on project keys SHALL quote every key, so a key that is a reserved word in the provider's query language is still a key. With an empty project list it SHALL register the hook without a project filter rather than with an empty one.

#### Scenario: a key that is a reserved word
- **GIVEN** the `jira-cloud` source with the projects `["GO", "ABC"]`
- **WHEN** its webhook create is rendered
- **THEN** the filter SHALL be `project in ("GO", "ABC")`
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/PackageProjectFilterTest.php::testEveryKeyIsQuoted` (phpunit); every key is quoted

#### Scenario: every project
- **GIVEN** the `jira-cloud` source with an empty project list
- **WHEN** its webhook create is rendered
- **THEN** the filter SHALL be empty, so the hook covers every project
- **AND** the registration SHALL NOT answer `missing-variable`
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/PackageProjectFilterTest.php::testAnEmptyProjectListLeavesTheFilterOut`; tests/Unit/Service/SourceWebhook/PackageProjectFilterTest.php::testAnEmptyProjectListIsNotRefused` (phpunit); an empty list leaves the filter out and is not refused

### Requirement: A provider secret is stored by credential name or the registration is undone

`registration.secretFrom.credentialRef` MAY name its credential by `credentialId` or by `credentialName`; a name SHALL be resolved to its id the way a call resolves it. When the provider's secret cannot be stored, the registration SHALL delete the hooks it just created at the provider and SHALL answer `secret-store-failed` with an explanation. A hook the provider refuses to delete SHALL stay in the state, so a later removal retries it.

#### Scenario: a secret stored by name
- **GIVEN** a source whose `secretFrom.credentialRef` is `{credentialName: "hook-secret"}`
- **WHEN** the provider answers a secret
- **THEN** the secret SHALL be written over the credential that name resolves to
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/BrokerWebhookSecretsTest.php::testANameIsResolvedToItsId` (phpunit); a credential name resolves to its id

#### Scenario: the secret cannot be stored
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testARefusedSecretWriteRollsTheRegistrationsBack` (phpunit)
- **GIVEN** a source with three per-event subscriptions and a broker that refuses the write
- **WHEN** its webhook is ensured
- **THEN** the three new subscriptions SHALL be deleted at the provider
- **AND** no id SHALL be left in the state
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testARefusedSecretWriteRollsTheRegistrationsBack`; tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testARefusedRollbackKeepsTheIdForRemoval` (phpunit); new subscriptions are deleted at the provider, a refused delete keeps its id

### Requirement: A configuration write keeps the webhook registration state

A source's `configuration.webhook.state` (the provider's hook ids and the fingerprint) is the only record of its hooks at the provider. Only the registration SHALL write it. Every other update of the source on OpenRegister's save path (a configuration PATCH, a save of a stale copy, any app or page) SHALL keep the stored state, so the hooks are never orphaned at the provider.

#### Scenario: a configuration PATCH without the webhook
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookStateKeeperTest.php::testAPatchWithoutTheWebhookKeepsTheState` and `tests/Unit/EventListener/WebhookStateGuardListenerTest.php::testAConfigurationPatchKeepsTheState` (phpunit)
- **GIVEN** a source with three registered subscriptions in its state
- **WHEN** its configuration is patched without a `webhook` key
- **THEN** the saved source SHALL still hold the three ids and the fingerprint
- **AND** the rest of the patch SHALL be saved as sent
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookStateKeeperTest.php::testAPatchWithoutTheWebhookKeepsTheState` (phpunit); the stored state survives a patch without the webhook

#### Scenario: a stale copy
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookStateKeeperTest.php::testAStaleStateIsReplacedByTheStoredOne` (phpunit)
- **GIVEN** the same source
- **WHEN** a copy read before the registration is saved, with an empty state
- **THEN** the saved state SHALL be the stored one
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookStateKeeperTest.php::testAStaleStateIsReplacedByTheStoredOne` (phpunit); the stored state replaces a stale one

#### Scenario: the registration writes the state
- @e2e exclude covered by `tests/Unit/EventListener/WebhookStateGuardListenerTest.php::testTheRegistrationsOwnWriteStands` and `tests/Unit/Service/SourceWebhook/WebhookStateKeeperTest.php::testAWriteIsMarkedOnlyWhileItRuns` (phpunit)
- **GIVEN** the same source
- **WHEN** the registration removes the hooks and writes an empty state
- **THEN** the empty state SHALL be saved
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookStateKeeperTest.php::testAWriteIsMarkedOnlyWhileItRuns`; tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testTheStateWriteIsMarkedAsTheRegistrations` (phpunit); the registration's own write is kept

### Requirement: A registration without a session finds its flow in the source's organisation

The registration runs from occ, cron and scheduled flows, without a session. When the source has an organisation and OpenRegister offers its organisation-scoped flow lookup, the registration SHALL read the flow there instead of through the session's catalogue, so a scheduled pass never reads an existing flow as absent and removes the registration. A flow of another organisation SHALL stay absent.

#### Scenario: a scheduled ensure
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php::testAFlowSlugIsLookedUpInTheSourcesOrganisation` (phpunit)
- **GIVEN** a source of organisation `org-a` whose hook delivers to an enabled flow of `org-a`, and no session
- **WHEN** its webhook is ensured
- **THEN** the flow SHALL be found and the registration kept
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/OpenRegisterWebhookFlowsTest.php::testASourceWithAnOrganisationFindsItsFlowWithoutASession` (phpunit); the flow is found in the source's organisation without a session

#### Scenario: an OpenRegister without the lookup
- **GIVEN** an OpenRegister that does not offer the lookup
- **WHEN** the webhook is ensured
- **THEN** the flow SHALL be read through the catalogue, as before
- @e2e exclude covered by `tests/Unit/Service/SourceWebhook/OpenRegisterWebhookFlowsTest.php::testTheCatalogueAnswersWithoutOrganisationOrLookup` (phpunit); the catalogue answers when the lookup is absent
