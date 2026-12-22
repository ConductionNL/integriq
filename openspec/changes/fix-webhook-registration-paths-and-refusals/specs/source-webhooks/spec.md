## ADDED Requirements

### Requirement: A refused registration explains itself from configuration

A source's `webhook.registration.refusals` MAY map an HTTP status to an explanation. When the provider refuses a create with that status, the registration SHALL answer `register-failed` with that explanation as its error. Other statuses SHALL keep the source's own error.

#### Scenario: the token may not manage the organisation's webhooks
- **GIVEN** a source whose registration explains status 403
- **WHEN** the provider answers the create with 403
- **THEN** the registration SHALL answer `register-failed` with the package's explanation

#### Scenario: a status the package does not explain
- **GIVEN** a source whose registration explains only status 403
- **WHEN** the provider answers the create with 500
- **THEN** the error SHALL be the source's own error

### Requirement: A registration with an empty required variable is refused

A source's `webhook.registration.requires` MAY list variable names. When one of them is empty after the caller's variables are applied, the registration SHALL send nothing and SHALL answer `missing-variable`, naming the variable.

#### Scenario: no project list
- **GIVEN** a source that requires `projects` with an empty project list
- **WHEN** its webhook is ensured
- **THEN** no request SHALL reach the provider
- **AND** the answer SHALL be `missing-variable` naming `variables.projects`

#### Scenario: the caller supplies the projects
- **GIVEN** the same source
- **WHEN** its webhook is ensured with the variable `projects` set to `["ALPHA"]`
- **THEN** the create SHALL be sent with the filter `project in (ALPHA)`

### Requirement: A project filter quotes its keys and is left out without projects

A package that filters a provider's hook on project keys SHALL quote every key, so a key that is a reserved word in the provider's query language is still a key. With an empty project list it SHALL register the hook without a project filter rather than with an empty one.

#### Scenario: a key that is a reserved word
- **GIVEN** the `jira-cloud` source with the projects `["GO", "ABC"]`
- **WHEN** its webhook create is rendered
- **THEN** the filter SHALL be `project in ("GO", "ABC")`

#### Scenario: every project
- **GIVEN** the `jira-cloud` source with an empty project list
- **WHEN** its webhook create is rendered
- **THEN** the filter SHALL be empty, so the hook covers every project
- **AND** the registration SHALL NOT answer `missing-variable`
