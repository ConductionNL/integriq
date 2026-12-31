## ADDED Requirements

### Requirement: A GitHub issue's milestone and planning land in planninq (REQ-ITS-051)

With `settings.planning.enabled`, `github-issue-inbound` MUST hand every issue whose repository `settings.planning.projects` names a project key for (or that the `*` entry covers) to `github-issue-planning` after its case is written. That flow MUST use the planninq `project` with that key, unchanged, or create one. The issue's milestone MUST be a `projectRelease` of that project with its title, description, `due_on` as `releaseDate`, and status `released` for a closed milestone and `planned` for an open one. The issue MUST be a planninq `task` with `zaakUuid` = its case, its title, its status through `settings.planning.taskStatus`, and `release` = the milestone's release, cleared when the issue has none. No GitHub reference MUST be written on a planninq object; the issue reference and key MUST live on the `github-planning-tasks` contract. The case MUST then carry no `mijlpaal` property. Without `planning.enabled`, or for a repository without a project key, nothing MUST be written to planninq.

#### Scenario: A milestone becomes a release
@e2e exclude a server-side flow with no screen of its own; covered by PHPUnit GitHubPlanningTest
- **GIVEN** planning on and an issue in milestone `v2` due 2027-01-31
- **WHEN** it syncs
- **THEN** a projectRelease `v2` with `releaseDate` 2027-01-31 and status `planned` exists, and the issue's task points at it

#### Scenario: The task plans the case
@e2e exclude a server-side flow with no screen of its own; covered by PHPUnit GitHubPlanningTest
- **GIVEN** an issue closed as not planned
- **WHEN** it syncs
- **THEN** its task has `zaakUuid` = its case and status `cancelled`

#### Scenario: A repository without a project key is not planned
@e2e exclude a server-side flow with no screen of its own; covered by PHPUnit GitHubPlanningTest
- **GIVEN** planning on and a repository `planning.projects` does not name
- **WHEN** an issue of it syncs
- **THEN** nothing is written to planninq and the case keeps its properties
