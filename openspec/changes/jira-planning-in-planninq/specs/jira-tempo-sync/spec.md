## ADDED Requirements

### Requirement: A Jira issue's planning lands in planninq (REQ-JTS-083)

With `settings.planning.enabled`, `jira-issue-upsert` MUST hand every issue that is not restricted to `jira-issue-planning` after its case is written. That flow MUST use the planninq `project` whose `key` is the issue's Jira project key, unchanged, or create one with that key, the Jira project's name and `settings.planning.projectStatus`. A key planninq does not accept MUST NOT be planned. The issue's sprint MUST be an `iteration` of that project with the sprint's name, goal, dates and state through `settings.planning.sprintStatus`; its fixVersion a `projectRelease` with its name, description, dates and status (archived, released, planned). The issue MUST be a planninq `task` with `zaakUuid` = its case, title, status, priority, `issueType`, `iteration`, `release`, `epic` (the parent epic's task once it exists in the same project), `storyPoints` and `estimateSize`. No Jira id or key MUST be written on a planninq object; the issue id and key MUST live on the `jira-planning-tasks` contract. The case MUST then carry no `sprint`, `schatting` or `tshirt` property. Without `planning.enabled` nothing MUST be written to planninq.

#### Scenario: A Jira project becomes a planninq project
@e2e exclude a server-side flow with no screen of its own; covered by PHPUnit JiraPlanningTest
- **GIVEN** planning on and an issue of Jira project `CON`, and no planninq project with key `CON`
- **WHEN** `jira-issue-upsert` runs
- **THEN** a planninq project with key `CON` is created; a project that already has key `CON` is used as it is

#### Scenario: A sprint becomes an iteration
@e2e exclude a server-side flow with no screen of its own; covered by PHPUnit JiraPlanningTest
- **GIVEN** an issue in active sprint 12
- **WHEN** it syncs
- **THEN** an iteration of the project carries sprint 12's name, goal, dates and status `active`, and the task's `iteration` points at it

#### Scenario: A fixVersion becomes a release
@e2e exclude a server-side flow with no screen of its own; covered by PHPUnit JiraPlanningTest
- **GIVEN** an issue with fixVersion `1.4`
- **WHEN** it syncs
- **THEN** a projectRelease `1.4` carries its description, dates and status, and the task's `release` points at it

#### Scenario: The task plans the case
@e2e exclude a server-side flow with no screen of its own; covered by PHPUnit JiraPlanningTest
- **GIVEN** an issue with an estimate and a t-shirt size, under an epic
- **WHEN** it syncs
- **THEN** its task carries `zaakUuid`, status, priority, `issueType`, `storyPoints`, `estimateSize` and the epic's task, and no Jira key

#### Scenario: Planning moves the sprint and the estimate off the case
@e2e exclude a server-side mapping with no screen of its own; covered by PHPUnit JiraPlanningTest
- **GIVEN** planning on
- **WHEN** the case is written
- **THEN** it has no `sprint`, `schatting` or `tshirt` property

### Requirement: Tempo hours book to the planninq project of their Jira project key (REQ-JTS-084)

A time entry's `projectId` MUST be `settings.tempo.projectMap[<key>]` when the organisation maps the key, else, with `settings.planning.enabled`, the planninq project whose `key` is the worklog's Jira project key, else the uuid `jira-issue-planning` creates that project with. Without planning on, no planninq read MUST be made.

#### Scenario: An entry books to the found project
@e2e exclude a server-side flow with no screen of its own; covered by PHPUnit JiraPlanningTest
- **GIVEN** a planninq project with key `CON`
- **WHEN** a worklog on `CON-42` syncs
- **THEN** the entry's `projectId` is that project's uuid

#### Scenario: An entry books to the project the planning will create
@e2e exclude a server-side flow with no screen of its own; covered by PHPUnit JiraPlanningTest
- **GIVEN** no planninq project with key `CON` yet
- **WHEN** the worklog syncs
- **THEN** `projectId` is the uuid `jira-issue-planning` creates the `CON` project with
