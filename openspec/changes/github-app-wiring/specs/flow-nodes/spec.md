# Delta: flow-nodes

## ADDED Requirements

### Requirement: A source hands its calls to a connected preferred source
A source MAY declare `configuration.preferSource` with `source` (a source reference) and
`whenSet` (a dot path in that source's configuration, default `authentication.credential`).
When the preferred source resolves and holds a value at `whenSet` (not null, empty, an empty list
or false), a source-call step that names the preferring source SHALL send its calls through the
preferred source, and a source-webhook-ensure step SHALL treat the preferring source as inactive
so its own registered hooks are removed. When the preferred source does not resolve or is not
connected, both steps SHALL behave as if no preference were declared.

#### Scenario: The steps call through the connected app
- GIVEN source `token-api` declares `preferSource` `{source: example-app, whenSet: registration.state.installed}`
- AND source `example-app` records `registration.state.installed: true`
- WHEN a source-call step that names `token-api` runs
- THEN the call goes through `example-app`

#### Scenario: Without a connected app nothing changes
- GIVEN the same `token-api` and an `example-app` whose registration records no installation
- WHEN a source-call step that names `token-api` runs
- THEN the call goes through `token-api`

#### Scenario: A handed-over source removes its own hooks
- GIVEN `token-api` with registered repository hooks prefers a connected `example-app`
- WHEN the source-webhook-ensure step runs for `token-api`
- THEN the registration runs as inactive and removes the hooks
