# Proposal: TraceDetail is a manifest page

## Why

`TraceDetail` (`/traces/:id`) is a routed `type: "custom"` page, so it does not share the fleet's header, actions and cards. It is converted to a `type: "detail"` page over the shared widgets (ConductionNL/integriq#6269, part of #5873).

## What changes

- `TraceDetail` becomes a detail page over `GET /api/execution-traces/{id}`. Its facts widget carries the status, entry point, timings, error and a link to the replayed trace.
- Replay is two header actions on the replay route. The dry-run preview posts `force: false` and opens the new preview trace. The forced replay posts `force: true` behind the shared confirm dialog. A job trace has no dry run, so only the forced replay is offered on it.
- The step timeline and Save as test case are the `TraceSteps` body widget. `TraceTimelineWidget` moves next to it.
- `TraceDetailPage` and its spec are deleted.

## Decision

The dry-run and the forced replay are two actions instead of one action with the shared `preview` option. `preview` is a GET, and a dry-run replay records a trace, so it would write on a GET. The dry-run preview is its own trace page instead, linked to the original by `replayOf`.
