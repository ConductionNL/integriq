# Tasks: github-app-connection

## 1. Shared connection

- [x] 1.1 Move `GitHubAppTokenProvider` and `GitHubAppCredentialReader` to `OCA\Integriq\Service\GitHubApp`, behaviour unchanged; the issue-tracker sync builds its adapter from them (REQ-GHA-001). Verify: the issue-tracker-sync PHPUnit tests pass unchanged apart from the namespace.
- [x] 1.2 The credential may carry `webhookSecret`; it is never returned. Verify: `GitHubAppConnectionTest::testTheWebhookSecretIsOptional`.

## 2. Connection test and permissions

- [x] 2.1 `GitHubAppConnectionCheck` and the admin endpoint `POST /api/github-app/connections/test` (REQ-GHA-002). Verify: PHPUnit against recorded GitHub answers in `tests/fixtures/github-app/`.
- [x] 2.2 `GitHubAppPermissions` with the warnings per consumer (REQ-GHA-003). Verify: PHPUnit.

## 3. Screen

- [ ] 3.1 Draw board `IqGitHubAppConnection` in the design-system repo and publish it on identity.conduction.nl/screens. Verify: the board URL renders.
- [ ] 3.2 The connection section on the Connections tab after the board. Verify: Playwright.

## 4. Docs and close out

- [x] 4.1 `docs/features/github-app-connection.md`: every click in GitHub, the permissions per consumer, the webhook URL and secret, installing the App, where each value goes, the connection test and rotating the key (REQ-GHA-004).
- [ ] 4.2 Tick `issue-tracker-sync` 5.2 against these docs and point FOR-RUBEN at the page.
- [ ] 4.3 Archive the change.
