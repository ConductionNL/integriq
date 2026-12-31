# Proposal: a Jira case is owned by its behandelaar

## Why
On cloud.conduction.nl the Jira backfill wrote about 9,000 dossiq cases, and every one is owned by
the account the sync runs as. Jira is being shut down and cloud is the archive, so a case should
belong to the person who worked on it: the issue's assignee (behandelaar), or its reporter (melder)
when nobody is assigned (Ruben, 25 Dec 2026). The same backfill ran before the origin marker of
`no-publish-from-other-tracker` (REQ-ITS-040), so its cases also lack `originSystem`.

Tracking stories: ConductionNL/integriq#5263 and ConductionNL/integriq#5259.

## What changes
- `jira-issue-upsert` passes `owner: ["{{facts.behandelaar}}", "{{facts.melder}}"]` to the case
  write's `owner` option, which OpenRegister's object-write step gained in openregister#17154.
  OpenRegister takes the first candidate that names an existing account (enabled or disabled), so
  an assignee without an account falls back to the reporter. `behandelaar` and `melder` are the
  uids the facts already resolve through the user map (else from the display name, for which a
  disabled account exists). A mapping cannot ask which accounts exist (`resolveUser` answers only
  enabled accounts), which is why the fallback happens in the write step. A reassignment in Jira
  moves the owner on the next poll or webhook delivery.
- The README says who owns a case, which right the flow's `runAs` account needs, the minimum
  OpenRegister, and how one resync corrects owner, melder, behandelaar and origin together.

## Out of scope
- Running the resync on cloud.conduction.nl: the coordinator does that after the release.
- The result objects keep the sync account as owner.
