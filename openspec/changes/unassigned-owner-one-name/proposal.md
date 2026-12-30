# Proposal: one setting name for the owner of an unassigned case

## Why
The owner of a case nobody is assigned to is `caseOwner` in `jira-tempo-settings` and `unassignedOwner` in `github-issues-settings`. An organisation that runs both packages fills the same account under two names, and an overlay rule written for one does nothing in the other.

Story: ConductionNL/integriq#5721 (epic #5716).

## What changes
- `jira-tempo-settings` gets `unassignedOwner`, the name GitHub already uses. `caseOwner` stays as its former name.
- `jira-issue-upsert` names the owner candidates in order: the assignee's account, `unassignedOwner`, `caseOwner`.

## Out of scope
- Removing `caseOwner`: existing overlays keep working until they are rewritten.
