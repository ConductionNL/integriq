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
- @e2e exclude Word hosts the pane and cannot be driven from Playwright; covered by PHPUnit on OfficeIntakeController and OfficeDocumentAdapter, vitest on the pane, and a manual check listed in tasks

#### Scenario: a document no rule matches waits in the inbox
- GIVEN no routing rule matches the document
- WHEN a user sends it from the pane
- THEN the message is held with its file and the pane says it waits in the intake inbox
- @e2e exclude as above

#### Scenario: someone without the action is told why
- GIVEN a user who does not hold the `intake.document` action
- WHEN they send a document
- THEN nothing is routed and the pane says an administrator must grant it

#### Scenario: the manifest names this instance
- GIVEN an administrator on the integriq admin page
- WHEN they download the Word and Excel add-in manifest
- THEN it is a task pane add-in for Word and Excel whose source location is this instance's `/office/pane` route
