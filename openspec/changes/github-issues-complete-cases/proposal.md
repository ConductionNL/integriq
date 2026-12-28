# Proposal: GitHub issues land complete in dossiq cases

## Why

The `github-issues` package imports an issue as a case, but much of the issue does not arrive. The assignees land as JSON text in the free property `toegewezen`, with the raw login when the user map does not know it, so dossiq's `assignee` stays empty. The labels are JSON text in `properties[labels]` and become tags only for stories. The author, the open and close dates, the state reason and the milestone's due date are dropped. Comments arrive only through the webhook, so the poll never backfills them, and their time is lost. One repository that answers 404, 409, 410 or 422 fails the whole poll.

The sync is not enabled on cloud yet (ConductionNL/hydra#857), so this change fixes the package before the first import and there is no stored data to repair.

Ruben decided on 28 Dec 2026 that an issue nobody is assigned to on GitHub is unassigned on cloud.

## What changes

- The case's `assignee` is the first assignee `settings.userMap` maps, empty when none does; the case is owned by that user, or by `settings.unassignedOwner` (empty: the run identity), never by an unmapped login. Unmapped logins are reported in `facts.unmapped`.
- The labels are the case's `tags` for every issue. A tag with the publication prefix (`publicatie:`) belongs to the publish flow and is kept. Every mapping that read `properties[labels]` reads the tags: the merge sides, the story structure, the story status, the outbound changes and the publish candidate. The outbound flow listens to `tags`.
- `startDate` is the day the issue was opened, `endDate` the day it was closed (a reopened issue clears it), `plannedEndDate` the milestone's due date while the case has none of its own. The milestone title stays in `mijlpaal`; milestones move to planninq later.
- The mapped author becomes the case's initiator: a `role` of the case type's `genericRole: initiator` role type, with the author as participant.
- A closed issue gets a `result` of the type `settings.resultTypes[caseType][state_reason]` names (`completed`, `not_planned`).
- The case write runs as an import (`lifecycle: import`). OpenRegister has no way to backdate an object's own `created`, so the issue's creation time is `startDate`.
- On the poll, `github-issue-inbound` reads the comments of an issue that has any and files them as notes, each once by comment id, with the comment's own time, through the source's rate pacing (`pollComments` turns it off). A note's text is the comment's text only; the login, the address and the times are the note's source fields and metadata.
- A repository whose read fails is logged and skipped with its cursor held (`onError: continue` on the poll's read), and the other repositories sync.
- Property definitions can be given per case type (`propertyDefinitions[caseType][name]`), so one overlay covers several case types. The package ships none; the README gives the values for dossiq's `conduction-issues` case types.

## Out of scope

- Moving the external ids (`externalReference`, `externeSleutel`, `repository`, `issueNummer`, `issueUrl`) to contracts (#5295).
- Writing a changed `assignee` back to GitHub (#5686).
- Milestones as planninq releases.
