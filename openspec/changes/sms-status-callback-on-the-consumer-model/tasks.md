# Tasks: sms-status-callback-on-the-consumer-model

- [x] `WebhookProfiles::smsStatus()` (`sms-status-webhook`, schema `sms_message`, actions read and update) in the fixed catalogue; `WebhookProfilesTest`.
- [x] `WebhookConnection::authorize()` and `WebhookGate::identifyAccount()`: consumer, account and rights without a body signature, 503 and the admin alert when one is missing; `WebhookGateIdentifyAccountTest` over the connection world.
- [x] `SmsStatusController::status()` resolves the account first and runs `sourceFor()` and `receive()` inside `deliver()`; a thrown write answers `notStored()`; `SmsStatusControllerTest` (order of calls, 503 before the token is looked at, refused write 503) and `SmsStatusWebhookConsumerTest` (the source read runs as the connection's account, the account is restored).
- [ ] e2e `sms-providers.spec.ts`: the Twilio receipt test configures the `sms-status-webhook` connection with an account before it posts, then runs live (the live lane reruns sms-providers).
