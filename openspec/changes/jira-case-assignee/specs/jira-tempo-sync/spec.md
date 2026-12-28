## MODIFIED Requirements

### Requirement: A Jira case is owned by its behandelaar (REQ-JTS-036)

Amended on 28 Dec 2026 (Ruben): the behandelaar is the case's `assignee`, an issue unassigned in Jira is unassigned on cloud, and the owner follows the same rule; this replaces the melder fallback. Archive this change after `jira-case-owner`, which adds the requirement.

The Jira sync MUST write the case's `assignee` as the account the issue's Jira assignee resolves to through OpenRegister's `resolveUser` (the `userMap` entry, then a unique e-mail address, then a unique display name), and MUST write it empty when the issue is unassigned or the assignee has no account. It MUST NOT invent a uid from a display name or an account id, and MUST NOT put the reporter in `assignee`. The case owner MUST be that same account; when there is none, the owner MUST be `settings.caseOwner` (the account the sync runs as), never the reporter. A change of assignee in Jira, its removal included, MUST be written on the next write. The reporter MUST land in `initiatorDisplayName` and, when the reporter has an account and the case type names a reporter role type, in an initiator role row of the case. A changed `assignee` in dossiq MUST be written back to Jira, and an emptied one MUST unassign the issue. `@self.created` and `@self.updated` stay the import date, because OpenRegister stamps them on save.

#### Scenario: A mapped assignee is the case's assignee and owner
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseOwnerTest through OpenRegister's real mapping engine
- **GIVEN** a Jira issue with an assignee that resolves to a cloud uid
- **WHEN** `jira-issue-upsert` writes its case
- **THEN** the case's `assignee` and owner are that uid

#### Scenario: An unassigned issue is unassigned on cloud
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseOwnerTest
- **GIVEN** a Jira issue without an assignee, or with an assignee who has no account
- **WHEN** `jira-issue-upsert` writes its case
- **THEN** the case's `assignee` is empty and its owner is `settings.caseOwner`, not the reporter

#### Scenario: A removed assignee empties the case's assignee
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseOwnerTest
- **GIVEN** a case whose Jira assignee is removed
- **WHEN** the webhook or the poll syncs it
- **THEN** the case's `assignee` becomes empty

#### Scenario: No uid is invented
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseOwnerTest
- **GIVEN** an assignee, reporter or status-history author without an account
- **WHEN** the facts are computed
- **THEN** no uid is written for that person (no slug of the display name, no `ex-` id)

#### Scenario: The reporter is the initiator
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseOwnerTest
- **GIVEN** a Jira issue whose reporter resolves to a uid and a case type with a reporter role type in `initiatorRoleTypes`
- **WHEN** `jira-issue-upsert` writes its case
- **THEN** the case's `initiatorDisplayName` is the reporter's name and an initiator role row names the reporter as participant

#### Scenario: An emptied assignee unassigns the Jira issue
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraTempoOutboundPackageTest
- **GIVEN** a case linked to a Jira issue whose `assignee` is emptied in dossiq
- **WHEN** `jira-case-assignee` runs
- **THEN** it sets the issue's assignee to none (`accountId: null`)

## ADDED Requirements

### Requirement: Jira case fields land in dossiq's own fields (REQ-JTS-038)

The Jira sync MUST write the Jira priority as the case's `priority`, through `priorityLevels`, together with the `impact` and `urgency` (`priorityPairs`) that dossiq derives that priority from, and MUST NOT write a `prioriteit` property. In `caseTypes: single` mode it MUST give a property the `propertyDefinition` its name has in `propertyDefinitions`, MUST write the acceptance criteria, first response and board meeting fields, and MUST route the case type through `typeCaseTypes` by the issue's type (`epic` for an epic-level issue type), writing no `type` property when routed. A restricted issue MUST be imported with `confidentiality` `vertrouwelijk`, as MUST an issue whose restricted fact is not known to be false, and MUST NOT get a reporter role. A Duplicate or Cloners link MUST be a `relatedCases` entry with its `aardRelatie` from `linkRelations`; a blocks link stays in `blockingCases`. A watcher MUST follow the case when they resolve to an account through `resolveUser`. The tags MUST NOT repeat the Jira status, resolution or component.

#### Scenario: The Jira priority is the case priority
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseFieldsTest
- **GIVEN** a Jira issue with priority Highest, High, Medium or Low
- **WHEN** `jira-issue-upsert` writes its case
- **THEN** the case's `priority` is urgent, high, normal or low, with the impact and urgency that derive it

#### Scenario: Single mode writes definitions and keeps custom fields
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseFieldsTest
- **GIVEN** `caseTypes: single` with `propertyDefinitions` and the acceptance, first response and board meeting fields configured
- **WHEN** a case is written
- **THEN** each property with a definition carries its id, and the three fields are written as properties

#### Scenario: The issue type selects the case type
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseFieldsTest
- **GIVEN** `typeCaseTypes` naming a case type for `bug` and for `epic`
- **WHEN** a Bug or an Epic is written
- **THEN** its case has that case type and no `type` property; a type without an entry keeps the default case type and its `type` property

#### Scenario: A restricted issue is imported as confidential
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseFieldsTest
- **GIVEN** a Jira issue with an issue restriction
- **WHEN** `jira-issue-upsert` runs
- **THEN** its case is written with `confidentiality` `vertrouwelijk` and without a reporter role

#### Scenario: Links keep their type
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseFieldsTest
- **GIVEN** an issue with Duplicate, Cloners, Blocks and Relates links to stored cases
- **WHEN** the relations pass runs
- **THEN** the duplicate is a related case `onderwerp`, the clone a related case `vervolg`, the blocker a blocking case and the relates link an associated case

#### Scenario: Watchers resolve through resolveUser
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraCaseFieldsTest
- **GIVEN** watchers in the user map, known by e-mail, known by display name, and unknown
- **WHEN** the watchers are synced
- **THEN** the first three follow the case, each once, and the unknown one does not
