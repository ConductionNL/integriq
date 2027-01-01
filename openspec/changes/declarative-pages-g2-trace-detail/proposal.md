# Trace detail as a declared detail page

## Why

`TraceDetail` on `/traces/:id` is a routed `type: "custom"` page (`TraceDetailPage`, 399 lines) that shows one execution trace's step timeline and a two-step Replay: a dry-run preview first, then a separately confirmed forced replay (integriq#6269). The manifest can declare it now: nextcloud-vue 2.313.0-dev.44 ships `api-call` header actions with a confirm dialog and a GET `preview` that the dialog shows before it commits (not usable here, see below).

## What changes

- `TraceDetail` becomes a `type: "detail"` page over `entitySource: "endpoint"` at `/apps/integriq/api/execution-traces/{id}`, with a facts widget (entry point, started, finished, duration, replay of, status) and the existing `TraceTimelineWidget` as a body widget for the steps.
- The Replay action becomes an `api-call` header action: `confirm: true`, a `preview` that GETs the dry-run, and a commit that POSTs the forced replay.
- Open design point: the dialog's `preview` is a GET, but a dry run writes a new linked trace (REQ-005), so a GET route for it would not be safe. The plan is two header actions instead: "Replay (dry-run preview)" as a POST that opens the new preview trace's own page, and "Force replay (real write)" as a confirmed POST with `force: true`, shown only on a dry-run trace. Opening the preview trace needs the replay answer to carry a page address (`openResponse`), a small addition to the replay response.
- "Save as test case" stays reachable through the body widget that mounts `SaveTestCaseModal` for a trace with a mapping or synchronization step.
- `TraceDetailPage.vue` and its custom registry entry are removed.

## Impact

- `src/manifest.json`, `src/registry.js`, `appinfo/routes.php`, the execution trace controller and its tests, `tests/vitest` specs of the old page.
- Spec `execution-trace`: the traces UI requirement names the declared page and the preview route.
