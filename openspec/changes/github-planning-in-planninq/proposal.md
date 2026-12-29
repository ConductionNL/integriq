# Proposal: GitHub milestones and issues land in planninq

## Why
Ruben decided on 28 Dec 2026 that a GitHub milestone is a planninq `projectRelease` and every GitHub issue a planninq `task` linked to its dossiq case. Today the milestone lands as the free string property `mijlpaal` on the case.

Story: ConductionNL/integriq#5718 (epic #5716).

## What changes
- New sub-flow `github-issue-planning`, called by `github-issue-inbound` after the case write when `settings.planning.enabled` and `settings.planning.projects` names a project key for the issue's repository (or `*`). It reads the planninq project by key, creates it when missing, upserts the milestone's release and the issue's task. The writes are imports and patches.
- New mappings `github-issue-plan-facts`, `github-issue-plan-objects`, `github-issue-to-planninq-task`; new contract-only synchronization `github-planning-tasks`.
- `github-issue-to-case` writes no `mijlpaal` property when planning is on.
- `github-issues-settings.planning`: `enabled` (false), `projects`, `projectStatus`, `taskStatus`.

## Out of scope
- A released state from a closed milestone while planninq keeps it to its ship action: planninq#1910.
- Story branches as planninq `forgeLink`s.
