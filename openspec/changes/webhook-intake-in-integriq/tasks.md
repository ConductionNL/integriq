# Tasks: webhook-intake-in-integriq

Spec only in this PR. Implementation starts after Ruben answers the open questions in
`proposal.md` and after the OpenRegister counterpart lands its contracts (its tasks 1 and 2).

- [ ] 1. `webhookDelivery` schema in integriq's register fragment (`lib/Settings/register.d/`), with property titles and descriptions (REQ-WHI-003). Test: register validation, `tests/Unit/Settings/`.
- [ ] 2. `Service/WebhookIntake/Admission`: token lookup through `FlowWebhookTargetReaderInterface`, size limit, profile, `HmacCheck` from the node's `verification` and `verifyHmac` (REQ-WHI-001, REQ-WHI-002). Test: `tests/Unit/Service/WebhookIntake/AdmissionTest.php` with synthetic fixtures.
- [ ] 3. `Service/WebhookIntake/TrafficLog`: one object per call, header allowlist, no body for a refusal (REQ-WHI-003). Test: `TrafficLogTest.php` asserting no secret header, signature or token is stored.
- [ ] 4. `Service/WebhookIntake/Delivery`: store, start through `FlowRunStarterInterface` with the idempotency key, 202 on failure, sync mode for response-declaring flows (REQ-WHI-004). Test: `DeliveryTest.php` with a fake starter.
- [ ] 5. `BackgroundJob/WebhookDeliveryRetry` and `BackgroundJob/WebhookTrafficRetention` (REQ-WHI-003, REQ-WHI-004). Tests for both.
- [ ] 6. `Controller/WebhookIntakeController` and the two routes, `#[PublicPage]`, `#[NoCSRFRequired]` (REQ-WHI-001). Test: controller test with every refusal answering the same shape.
- [ ] 7. `WebhookIntakeInterface` registered for OpenRegister's forwarding alias (design D8). Test: forwarding a raw call gives the same outcome as a direct call.
- [ ] 8. Manifest pages `webhook-traffic` and its detail, the replay action `webhooks.replay` in the action matrix (REQ-WHI-005). Test: `tests/e2e/webhook-traffic.spec.ts`, `npm run check:manifest`.
- [ ] 9. `OpenRegisterWebhookFlows` builds the integriq address (REQ-WHI-006). Test: `OpenRegisterWebhookFlowsTest.php`, `WebhookRegistrationTest.php`.
- [ ] 10. Docs: "Incoming webhooks" in `docs/features/`, and the address change in the configuration package guide.
- [ ] 11. Translations: every new string in `l10n/source/en.json` and `nl.json`, then `npm run l10n:build`.
