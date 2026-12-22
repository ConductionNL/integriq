# Webhook registration: right Tempo paths, explained refusals, no empty Jira filter

## Why
The live webhook test of 22 Dec 2026 found three registration faults:
- Tempo answered 404 on `https://api.tempo.io/4/4/webhooks/subscriptions`: the source location ends in `/4`, and the package paths started with `/4/` as well.
- GitHub answered 403 when the token could not manage organisation webhooks, and the registration only reported "HTTP 403".
- Jira answered 400 to the filter `project in ()`: the registration rendered with an empty project list.

## What changes
- `atlassian-jira-tempo` package: the Tempo create, read, refresh and delete paths are relative to the `/4` location. The older `TempoWebhookRegistration` endpoint gets the same fix.
- Generic `registration.refusals`: a package can explain a refused registration per HTTP status. The `github-issues` package explains its 403 (the Organization permission "Webhooks: Read and write", or `admin:org_hook` on a classic token).
- Generic `registration.requires`: a registration names the variables that must not be empty. With one empty it sends nothing and answers `missing-variable`, naming the variable. The `jira-cloud` source requires `projects`.

## Impact
- No provider-specific code: the explanations and requirements are package configuration.
- `WebhookRun::refusalFor()` and `missingVariable()`, `WebhookRegistration::missing()`.
