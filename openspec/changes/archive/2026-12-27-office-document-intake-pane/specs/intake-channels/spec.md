## ADDED Requirements

### Requirement: A Word or Excel user sends the open document to intake from a task pane (REQ-ODI-001)

Integriq MUST serve an Office add-in manifest for Word and Excel and a task
pane. The pane MUST read the whole open document and post it, with its title
and application, to `POST /api/office-intake/document` as the signed-in user.
Integriq MUST take the document in as an `office-document` intake message
whose text and `fields.title` are the title, whose `fields.host` is `word` or
`excel`, and whose one attachment is the document, and MUST route it through
the routing rules. A document no rule matches MUST be held in the intake
inbox with its file. The pane MUST tell the user whether the document opened
a case or waits in the inbox. A user without the `intake.document` action
MUST see why, not a bare error.

#### Scenario: a Word document becomes a case
- GIVEN a routing rule on channel `office-document` whose condition is `fields.title` contains "Aanvraag" and whose target is the permit case type
- WHEN a user sends the open Word document titled "Aanvraag dakkapel" from the pane
- THEN the message is routed, the case app opens a permit case for it, and the document is handed over with it
- @e2e exclude covered by `tests/Unit/Controller/OfficeAddinControllerTest.php::testASentDocumentIsRoutedAsAnOfficeDocumentMessage` (phpunit); a send from the pane is routed as an `office-document` message titled "Aanvraag dakkapel" with the document's bytes as its attachment, and the answer names the case it opened (`routed`, targetSchema `case`, targetRef); the pane reads that answer as "Opened a case" (`tests/vitest/officePane.spec.js`). Opening the case from the route is the routing engine's, covered by its own tests

#### Scenario: a document no rule matches waits in the inbox
- GIVEN no routing rule matches the document
- WHEN a user sends it from the pane
- THEN the message is held with its file and the pane says it waits in the intake inbox
- @e2e exclude covered by `tests/Unit/Controller/OfficeAddinControllerTest.php::testADocumentNoRuleMatchesSaysItIsHeld` (phpunit); with no rule matching the send answers 201 `held` with no target, and the pane shows "In the intake inbox" (`tests/vitest/officePane.spec.js::says the document waits in the inbox when no rule matched`)

#### Scenario: someone without the action is told why
- GIVEN a user who does not hold the `intake.document` action
- WHEN they send a document
- THEN nothing is routed and the pane says an administrator must grant it
- @e2e exclude covered by `tests/Unit/Controller/OfficeAddinControllerTest.php::testSomeoneWithoutTheActionIsRefusedAndNothingIsRouted` (phpunit); a caller without `intake.document` gets 403 and no message is routed, and the pane answers a 403 with "Ask an administrator" (`tests/vitest/officePane.spec.js::says why when the person may not send`)

#### Scenario: the manifest names this instance
- GIVEN an administrator on the integriq admin page
- WHEN they download the Word and Excel add-in manifest
- THEN it is a task pane add-in for Word and Excel whose source location is this instance's `/office/pane` route
