# Delta for declarative-pages

## ADDED Requirements

### Requirement: The TraceDetail page is manifest config over the shared detail page type

The execution trace detail SHALL be declared in `src/manifest.json` as a detail page over the app's own endpoint, not as a `type: "custom"` page.

#### Scenario: The trace loads with its step timeline and Replay actions

- GIVEN the page `TraceDetail` on `/traces/:id`
- WHEN it loads
- THEN the manifest declares it as `type: "detail"` over `entitySource: "endpoint"` at `/apps/integriq/api/execution-traces/{id}`, with the step timeline as the `TraceSteps` body widget and the Replay dry-run and forced actions in the header, and `TraceDetailPage` is no longer a routed custom page

#### Scenario: A dry-run replay writes nothing and opens the preview

- GIVEN a trace that is not a job trace
- WHEN the user runs Replay (dry-run preview)
- THEN `POST /api/execution-traces/{id}/replay` is sent with `force: false` and the new preview trace opens on the same page

#### Scenario: A forced replay needs a confirmation

- GIVEN any trace
- WHEN the user runs Force replay (real write)
- THEN the shared confirm dialog opens first and `force: true` is sent only after the user confirms

#### Scenario: A job trace offers no dry run

- GIVEN a trace whose entry point is `job`
- WHEN the page renders
- THEN only the forced replay is offered

#### Scenario: A trace that does not exist or may not be seen shows the not-found state

- GIVEN a record id that does not exist or that the reader may not see
- WHEN the page loads
- THEN the endpoint answers 403 or 404 and the shared not-found state renders
