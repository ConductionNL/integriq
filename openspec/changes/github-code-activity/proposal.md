# GitHub code activity as day-timeline events

## Why

A developer who closes their day in Humaniq has to remember what they coded and on which
case. Integriq already holds the GitHub connection for the issue sync (webhook, poll,
`userMap`, request budget, processed-delivery guard). The same deliveries carry the commits
and pull requests that say what someone worked on, and the issues they name already map to
dossiq cases.

## What changes

- Integriq also takes `push`, `pull_request` and `pull_request_review` deliveries for the
  repositories in scope, through the existing webhook and poll.
- Each commit and pull request action of a mapped author becomes a code-activity event:
  Nextcloud user, time, kind (`commit`, `pr-opened`, `pr-updated`, `pr-reviewed`,
  `pr-merged`), repository, title, URL and the linked case uuid or none.
- Issue references (`#42`, `owner/name#42`, `Closes #42`) link the event to the case of
  that issue, through the external key `github:owner/name#42`.
- An unmapped author is recorded for nobody. An event is readable only by its own user.
- Events older than 90 days are removed.

## Impact

- New `lib/Service/CodeActivity/`: `IssueReferenceParser`, `CodeActivityEventMapper`, and
  (next) the store and the webhook hook.
- A `code-activity` schema in integriq's register, owner-only.
- Humaniq reads the contract (ConductionNL/humaniq#2028) as an optional source.
- Story: ConductionNL/integriq#5811.
