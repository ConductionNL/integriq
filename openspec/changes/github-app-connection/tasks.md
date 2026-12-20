# Tasks: github-app-connection

## 1. Shared connection

- [x] 1.1 Move `GitHubAppTokenProvider` and `GitHubAppCredentialReader` to `OCA\Integriq\Service\GitHubApp`, behaviour unchanged; the issue-tracker sync builds its adapter from them (REQ-GHA-001). Verify: the issue-tracker-sync PHPUnit tests pass unchanged apart from the namespace.
- [x] 1.2 The credential may carry `webhookSecret`; it is never returned. Verify: `GitHubAppConnectionTest::testTheWebhookSecretIsOptional`.

## 2. Connection test and permissions

- [x] 2.1 `GitHubAppConnectionCheck` and the admin endpoint `POST /api/github-app/connections/test` (REQ-GHA-002). Verify: PHPUnit against recorded GitHub answers in `tests/fixtures/github-app/`.
- [x] 2.2 `GitHubAppPermissions` with the warnings per consumer (REQ-GHA-003). Verify: PHPUnit.

## 3. Screen

- [ ] 3.1 Draw board `IqGitHubAppConnection` in the design-system repo and publish it on identity.conduction.nl/screens. Verify: the board URL renders.
  - Drawn 20 Dec 2026 as ConductionNL/design-system#1577 (`screens-src/zuiddrecht/IqGitHubAppConnection.dc.html`, built and checked locally at 1440 px); tick when it merges.
- [ ] 3.2 The connection section on the Connections tab after the board. Verify: Playwright.
  - Built 20 Dec 2026: `GitHubAppConnectionSettings`, section "GitHub App connection" on the Connections tab (credential id, Test connection, the App and account, permissions, events, webhook secret stored or not, repositories, a warning per consumer, the failed step with what to check); `tests/vitest/githubAppConnectionSettings.spec.js` (7) and `tests/e2e/github-app-connection.spec.ts` (scenario "The Connections tab names the failing step"). Tick after the Playwright run in CI.

## 4. Docs and close out

- [x] 4.1 `docs/features/github-app-connection.md`: every click in GitHub, the permissions per consumer, the webhook URL and secret, installing the App, where each value goes, the connection test and rotating the key (REQ-GHA-004).
- [x] 4.2 Tick `issue-tracker-sync` 5.2 against these docs and point FOR-RUBEN at the page.
  - Done 20 Dec 2026: 5.2 ticked; FOR-RUBEN's draft steps replaced by a pointer to this page.
- [ ] 4.3 Archive the change.
