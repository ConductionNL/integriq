# notifynl-sms-channel (delta)

## ADDED Requirements

### Requirement: A vendor delivery receipt acts as the SMS status connection's account (REQ-SMSP-006)

`POST /api/sms/{provider}/status/{token}` MUST resolve the `sms-status-webhook` consumer, its account and that account's `read` and `update` rights on `sms_message` before it looks at the token, as REQ-CM-020 of `consumer-management` describes, and MUST run the source lookup and every OpenRegister write as that account. The route token and the vendor's signature, checked with the source's own signing key (REQ-SMSP-004), take the place of the connection's body signature, and MUST be checked before the first write. A missing connection, account or right MUST answer 503, alert the administrators and write nothing. A wrong token or a bad signature MUST answer 401. A write OpenRegister refuses MUST answer 503, never 200. No system context is used and RBAC stays on.

#### Scenario: A signed receipt without a session is stored as the connection's account

- GIVEN an `sms-status-webhook` consumer whose account may read and update `sms_message` and read the SMS sources
- AND a message sent through a Twilio source
- WHEN Twilio posts a correctly signed delivered status to the source's callback URL without a session
- THEN the answer is 200
- AND the source is found and the message updated by that account
- @e2e sms-providers::a-twilio-delivery-receipt-marks-the-message-delivered

#### Scenario: A missing connection answers 503

- GIVEN no `sms-status-webhook` consumer, or one whose account lacks `read` or `update` on `sms_message`
- WHEN a receipt arrives
- THEN the answer is 503, the administrators are alerted and nothing is written
- @e2e exclude server-to-server webhook: covered by PHPUnit (`WebhookGateIdentifyAccountTest`, `SmsStatusControllerTest`)

#### Scenario: A refused write answers 503

- GIVEN an `sms-status-webhook` consumer and a correctly signed receipt
- WHEN OpenRegister refuses the account's update of the message
- THEN the answer is 503, so the vendor delivers again
- @e2e exclude server-to-server webhook: covered by PHPUnit (`SmsStatusControllerTest::testARefusedWriteAnswers503`)
