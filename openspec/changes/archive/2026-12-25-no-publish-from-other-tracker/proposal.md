# Proposal: a case synced from another tracker is never published to GitHub

## Why
Jira is being stopped and cloud.conduction.nl keeps its full history as the archive. Jira issues
hold client tickets and internal notes, and must not reach GitHub. Today that holds only by
circumstance: `github-case-publish` creates a new GitHub issue for any case with a
`publishTarget` and `publicatieStatus` `klaar`. The Jira sync leaves both fields empty, but one
person setting them on a Jira case publishes it. The content scrub catches secrets and personal
data, not client or internal content.

Tracking story: ConductionNL/integriq#5244.

## What changes
- The Jira sync (`jira-issue-to-case`, and its PHP mirror `JiraIssueCaseMapper`) writes the case's
  generic origin fields on every write: `originSystem` `jira-cloud` (the source the case came
  through) and `originIdentifier` (the issue key). dossiq declares both fields for any connected
  system (dossiq decision 206), so the marker is not a Jira project list and does not depend on the
  case type profile, unlike the case properties.
- `case-to-github-issue` gives such a case the `skipReason` "synced from another tracker", checked
  first. The flow's existing `ready` filter stops it before both `create` and `approved-create`,
  so no GitHub call is made, also for an approved proposal. `PublishCandidate` and
  `PublishCaseMapper` hold the same rule, and the parity test keeps them equal.
- A case made in dossiq has no `originSystem` and publishes as before.
- dossiq showing the publication fields of such a case read-only, with the reason, is its own
  story (ConductionNL/dossiq#10427): it needs a per-field condition in the shared form engine.

## Out of scope
- Write-back to Jira and Tempo (integriq#5240).
- Cases already synced before this change carry no `originSystem` until their next write; the
  next backfill or reconcile pass over them sets it. The GitHub flows stay disabled on
  cloud.conduction.nl until that has run.
