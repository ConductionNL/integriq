## MODIFIED Requirements

### Requirement: A send is a typed command with a tracked message (REQ-DPA-002)

Integriq MUST handle `DigitalPostSendRequestedEvent` by creating a
`digitalPostMessage` (`recipient`, `subject`, `body`, `attachments[]`,
`requestedBy`, lifecycle `queued`, `sent`, `delivered`, `read`, `failed`),
calling the source's provider, and answering the event's result slot with
the message id or a structured refusal. Every status change MUST dispatch
`DigitalPostDeliveredEvent` with the message id and `requestedBy`. A failed
send MUST keep the message and its attachments.

#### Scenario: dossiq sends a letter from a case
- GIVEN a case app dispatches `DigitalPostSendRequestedEvent` with a PDF and a BSN recipient
- WHEN integriq handles it against a mock-mode Berichtenbox source
- THEN a `digitalPostMessage` in `sent` exists, marked simulated, and the result slot carries its id
- AND a later status poll leaves it `sent` and dispatches no further `DigitalPostDeliveredEvent`, because the mock never reports a result; a letter reaches `delivered` only through the log binding or a live source
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/DigitalPostMockRoundTripTest.php` (phpunit); the real Berichtenbox provider over the mock client stores the letter `sent` and simulated, and a status poll changes nothing

#### Scenario: A failed send keeps the letter
- GIVEN the provider answers an error
- WHEN the send runs
- THEN the message is `failed` with `lastError` set and the PDF still attached
- @e2e exclude covered by `tests/Unit/Service/DigitalPost/DigitalPostServiceTest.php::testAFailedSendKeepsTheLetterAndItsAttachments` (phpunit); a refusing provider leaves the stored message failed with lastError set and its one PDF attachment kept, and the event carries the provider_refused refusal
