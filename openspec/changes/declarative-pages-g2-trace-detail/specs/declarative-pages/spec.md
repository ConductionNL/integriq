# Delta for execution-trace

## ADDED Requirements

### Requirement: The trace detail is a manifest page over the shared detail type

The trace detail SHALL be declared in `src/manifest.json` as a detail page over the execution trace endpoint, not as a `type: "custom"` page.

#### Scenario: The trace detail loads from the endpoint

- GIVEN the page `TraceDetail` on `/traces/:id`
- WHEN it loads
- THEN the manifest declares it as `type: "detail"` over `entitySource: "endpoint"` with the step timeline as a body widget, and `TraceDetailPage` is no longer a routed custom page

#### Scenario: Replay shows a dry run before it writes

- GIVEN a trace the reader may replay
- WHEN the reader starts Replay
- THEN a dry run writes a linked preview trace and opens it, and a real write happens only from that preview, after the reader confirms

#### Scenario: A trace the reader may not see

- GIVEN a trace id that does not exist or that the reader may not see
- WHEN the page loads
- THEN the shared not-found state renders
