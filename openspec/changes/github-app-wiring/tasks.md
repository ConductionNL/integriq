# Tasks

- [x] 1.1 `SourcePreference` reads `configuration.preferSource` and the connected check
- [x] 1.2 The source-call step calls through a connected preferred source
- [x] 1.3 The source-webhook-ensure step removes a handed-over source's hooks
- [x] 1.4 github-issues `github-api` prefers `github-app`; `github-app` gets its slug and `webhookFlow: github-webhook`
- [x] 1.5 PHPUnit tests with synthetic sources
- [x] 1.6 README: the shorter App setup
- [x] 2.1 Webhook trigger verifies with the App credential's `webhookSecret` without a hand edit (needs openregister#16830)
- [x] 2.2 Admin screen lists the repositories the App is installed on, with GitHub's install link when none (`installUrl`, vitest)
