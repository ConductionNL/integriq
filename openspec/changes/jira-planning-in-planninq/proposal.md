# Proposal: Jira planning lands in planninq

## Why
Ruben decided on 28 Dec 2026 that sprints, versions and estimates are planning, and planning lives in planninq: a Jira sprint is a planninq `iteration`, a fixVersion a `projectRelease`, every issue a planninq `task` linked to its dossiq case, one planninq `project` per Jira project key, and Tempo hours book to that project. Today the sprint and the estimate land as free string properties on the case (`sprint`, `schatting`, `tshirt`), the fixVersion is dropped, and a time entry's `projectId` is a derived uuid nothing resolves.

Stories: ConductionNL/integriq#5717 and #5719 (epic #5716). planninq's iteration schema: planninq#1877.

## What changes
- New sub-flow `jira-issue-planning`, called by `jira-issue-upsert` after the case write when `settings.planning.enabled` and the issue is not restricted. It reads the planninq project by key, creates it when missing, upserts the iteration and the release, reads the parent epic's task and upserts the issue's task. The writes are imports (`lifecycle: import`) and patches, so what planninq owns stays.
- New mappings `jira-issue-plan-facts`, `jira-issue-plan-objects`, `jira-issue-to-planninq-task`; new contract-only synchronization `jira-planning-tasks` (issue id and key to task).
- `jira-issue-to-case` writes no `sprint`, `schatting` or `tshirt` property when planning is on.
- `tempo-worklog-upsert` reads the planninq project of the worklog's Jira key when planning is on; `tempo-worklog-to-time-entry` books to it, after `tempo.projectMap` and before the derived uuid, which is the uuid a new planninq project gets.
- `jira-tempo-settings.planning`: `enabled` (false), `projectStatus`, `sprintStatus`, `taskStatus`.

## Out of scope
- planninq keeping a closed iteration, a released release and a sent task key from an import: planninq#1910.
- Branch and pull request links as planninq `forgeLink`s.
- Showing a case's task, iteration and release on the dossiq case page.
