# Tasks

- [x] 1. `WebhookRun::keys(context)` reads `registration.perValue`; `variables()` for requests without the full context.
- [x] 2. `WebhookRegistration`: `{{ key }}` in every request, delete rendered with `variables`, an empty list answers `no-targets` and removes what was registered.
- [x] 3. `github-api`: repository hooks per `variables.repositories`; README documents the organisation hook as an overlay choice.
- [x] 4. Tests: one hook per repository, a repository added re-registers, an empty list removes and answers no-targets, an organisation delete path renders its variable.
- [x] 5. Live: a repository hook on ConductionNL/openregister registered and removed through the source.
