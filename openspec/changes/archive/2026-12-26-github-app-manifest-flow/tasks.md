# Tasks

- [x] 1.1 Manifest builder with consumer permissions, absolute integriq URLs, webhook off for a non-public instance
- [x] 1.2 One-hour nonce bound to the administrator, refused when missing, expired or another user's
- [x] 1.3 Code conversion straight into the broker; App id, slug and owner on the connection
- [x] 1.4 Setup callback records the installation id and runs the connection test
- [x] 1.5 Manual fallback: App id, installation id and `.pem` upload into the broker
- [x] 1.6 Background reads without a session resolve through OpenRegister's system-operation API (REQ-GHA-008)
- [x] 1.7 The webhook consumer names the App credential; OpenRegister verifies the signature (REQ-GHA-008)
- [x] 1.8 An organisation owner is looked up before the browser leaves, from `ownerCheck` configuration, failing closed (REQ-GHA-009, hydra#868)
- [x] 2.1 Connections tab: owner, App name, Create GitHub App button, manual fallback
- [x] 2.2 Disconnect: confirm dialog, clears the facts and a stale sync credential, removes the broker credential, links the App on GitHub (REQ-GHA-010)
- [x] 2.3 A refused organisation is shown under the Organisation field, with the typed name kept (REQ-GHA-009)
- [x] 3.1 PHPUnit: manifest, nonce (missing, expired, other user), conversion with a recorded answer
- [x] 3.2 Playwright: the button posts the manifest; a mocked callback with a wrong state is refused
- [x] 3.3 PHPUnit: no-session resolve, broker-verified signature, fallback without the OpenRegister API
- [x] 3.4 PHPUnit and vitest: organisation, personal account, missing owner, rate limit, timeout, no `ownerCheck` (REQ-GHA-009)
- [x] 4.1 Docs lead with the one-click route
- [ ] 5.1 Ruben creates Conduction's App on cloud.conduction.nl with the button (manual step, not code; left open when the change was archived)
