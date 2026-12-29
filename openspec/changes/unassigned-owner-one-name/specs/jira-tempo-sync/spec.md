## ADDED Requirements

### Requirement: The owner of an unassigned case has one setting name in both issue packages (REQ-JTS-081)

`jira-tempo-settings` MUST name the owner of a case nobody is assigned to `unassignedOwner`, the name `github-issues-settings` uses. The case write of `jira-issue-upsert` MUST pass the owner candidates in this order: the assignee's account, `settings.unassignedOwner`, `settings.caseOwner`. `caseOwner` MUST keep working as the former name when `unassignedOwner` is empty.

#### Scenario: unassignedOwner owns an unassigned Jira case
@e2e exclude a server-side setting with no screen of its own; covered by PHPUnit JiraCaseOwnerTest
- **GIVEN** `unassignedOwner` is `integriq-sync`
- **WHEN** an unassigned Jira issue syncs
- **THEN** its case is owned by `integriq-sync`

#### Scenario: caseOwner still works as the former name
@e2e exclude a server-side setting with no screen of its own; covered by PHPUnit JiraCaseOwnerTest
- **GIVEN** only `caseOwner` is set
- **WHEN** an unassigned Jira issue syncs
- **THEN** its case is owned by the `caseOwner` account
