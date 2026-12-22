# Webhook registration: right Tempo paths, explained refusals, no empty Jira filter

## Why
The live webhook test of 22 Dec 2026 found three registration faults:
- Tempo answered 404 on `https://api.tempo.io/4/4/webhooks/subscriptions`: the source location ends in `/4`, and the package paths started with `/4/` as well.
- GitHub answered 403 when the token could not manage organisation webhooks, and the registration only reported "HTTP 403".
- Jira answered 400 to the filter `project in ()`: the registration rendered with an empty project list.
- Jira answered 400 again with keys in the list ("'GO' is een gereserveerd JQL-woord"): the keys were not quoted.

## What changes
- `atlassian-jira-tempo` package: the Tempo create, read, refresh and delete paths are relative to the `/4` location. The older `TempoWebhookRegistration` endpoint gets the same fix.
- Generic `registration.refusals`: a package can explain a refused registration per HTTP status. The `github-issues` package explains its 403 (the Organization permission "Webhooks: Read and write", or `admin:org_hook` on a classic token).
- Generic `registration.requires`: a registration names the variables that must not be empty. With one empty it sends nothing and answers `missing-variable`, naming the variable. `jira-cloud` does not use it: its filter quotes every key (`project in ("GO", "ABC")`), and an empty project list registers the hook without a project filter, the same way the `jira-issues` synchronization reads every project. The `jira-issues` JQL quotes its keys too.

- Tempo's subscriptions answered a secret that could not be stored: `secretFrom.credentialRef` shipped as `{credentialName}` and the write accepted only an id, so 3 subscriptions stayed at Tempo. A name is now resolved to its id, and a secret that cannot be stored rolls the new registrations back.
- The registration state lived in `configuration.webhook.state`, so a configuration PATCH overwrote the stored hook ids once and orphaned 3 Tempo subscriptions. Only the registration writes the state now: every other update of a source keeps the stored state (`WebhookStateGuardListener` on OpenRegister's updating event).
- The flow lookup answered "No such flow" without a session, so a scheduled ensure would remove a live registration. With OpenRegister's organisation-scoped lookup the registration reads the flow in the source's organisation; without it, the catalogue as before.

## Impact
- No provider-specific code: the explanations and requirements are package configuration.
- `WebhookRun::refusalFor()` and `missingVariable()`, `WebhookRegistration::missing()`.
