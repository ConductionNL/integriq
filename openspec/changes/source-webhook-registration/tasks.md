# Tasks: source-webhook-registration

- [x] 1. `Service/SourceWebhook/*`: the lifecycle, the call engine sender, the broker secrets, the flow hook address (REQ-SWH-001). Test: `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php` with a fake call engine (create, keep, recreate, refresh, delete, per-event secrets, failures).
- [x] 2. Node `integriq.source-webhook-ensure` and its registration (REQ-SWH-001). Test: `tests/Unit/Flow/SourceWebhookEnsureNodeTest.php`, `tests/Unit/Flow/FlowNodeListenerTest.php`.
- [x] 3. `POST /api/sources/{id}/webhook` and the "Register webhook" row action (REQ-SWH-001). Test: `tests/Unit/Flow/SourceWebhookEnsureNodeTest.php`, `tests/vitest/sourceWebhook.spec.js`.
- [x] 4. `configuration.webhook` stays out of a call's request (REQ-SWH-001). Test: `tests/Unit/Service/CallServiceTailBranchesTest.php`.
- [x] 5. Docs: "Keep a source's webhook registered" in `docs/features/flow-nodes.md`.
- [x] 6. An unreadable flow catalogue is an error, never absence: `OpenRegisterWebhookFlows::find()` throws `WebhookFlowsUnreadable` (logged) for anything but `DoesNotExistException`, and the registration answers `flow-unreadable` without touching its state (REQ-SWH-001). Test: `tests/Unit/Service/SourceWebhook/OpenRegisterWebhookFlowsTest.php`, `tests/Unit/Service/SourceWebhook/WebhookRegistrationTest.php`.
