# case-system-document-delivery Specification

## Purpose

A document filinq generated and stored, or a redacted copy it released, becomes a new document in the case system through a Documenten API push, related to its case, with the outcome written back onto the object that started it.

## Requirements

### Requirement: A push writes its outcome back onto the object that started it (REQ-CSD-001)

A push synchronization MUST be able to declare fields to set on its source object on success and on failure, filled from the target's answer or the error. The engine MUST write them once per finished attempt, MUST write the failure fields only when the retry budget is spent, and MUST NOT trigger the push again by that write.

#### Scenario: a delivery reaches the case system
- GIVEN a push with write-back `written_back` and the created object's URL
- WHEN the case system answers 201
- THEN the source object has status `written_back` and the URL as its external id, and no second push starts
- @e2e exclude covered by `tests/Unit/Service/SynchronizationOutcomeWriteBackTest.php::testAnAcceptedDeliveryIsMarkedWrittenBackWithTheDocumentUrl` (phpunit); written_back with resultExternalId = the document URL, saved silent so no second push

#### Scenario: the case system keeps refusing
- GIVEN a push whose target answers 400 on every attempt
- WHEN the retry budget is spent
- THEN the source object has status `writeback_failed` and the case system's message, written once
- @e2e exclude covered by `tests/Unit/Service/SynchronizationOutcomeWriteBackTest.php::testARefusedDeliveryIsMarkedFailedOnceWithTheCaseSystemsMessage` (phpunit); writeback_failed with the case system's message, one save

### Requirement: A filinq delivery becomes a document in the case system (REQ-CSD-002)

For a filinq `caseSystemDelivery` or a redacted `externalDocument` in `ready_for_writeback`, integriq MUST create a document with the delivery's metadata and file in the destination case system, over the ZGW Documenten API or StUF-ZDS as its source declares. Over ZGW it MUST upload the file in parts when the API asks for it and relate the document to the case when `zaakUrl` is set. When only a case identificatie is set (a redacted `externalDocument` carries `zaakIdentificatie`), it MUST look the case up in the Zaken API before creating anything, and refuse without creating a document when no case or more than one case answers. A redacted copy MUST carry the title suffix "(geanonimiseerd)" and the original's identificatie.

#### Scenario: an HR letter lands in the case file
- GIVEN humaniq generated a letter that filinq stored and queued for the Open Zaak source with a `zaakUrl`
- WHEN the push runs
- THEN an EnkelvoudigInformatieObject with the letter exists, related to that case, and the delivery reads `written_back` with the informatieobject URL
- @e2e exclude covered by `tests/Unit/Service/SynchronizationZgwDocumentPushTest.php::testALetterLandsInTheCaseFileAndTheDeliveryIsWrittenBack` (phpunit); the push creates the EnkelvoudigInformatieObject with the letter's name, format and both bestandsdelen, relates it to the zaak through zaakinformatieobjecten, and saves the delivery written_back with the informatieobject URL as resultExternalId

#### Scenario: a redacted copy finds its case by identificatie
- GIVEN a redacted `externalDocument` in `ready_for_writeback` whose `zaakIdentificatie` names one case in Open Zaak, and one whose identificatie names no case
- WHEN the push runs
- THEN the first becomes a new EnkelvoudigInformatieObject related to that case and reads `written_back`; the second creates no document and reads `writeback_failed` with "knows no case with identificatie"
- @e2e exclude covered by `tests/Unit/Service/SynchronizationZgwDocumentPushTest.php::testARedactedCopyFindsItsCaseByIdentificatie` (phpunit); the known identificatie becomes a document related to that case and reads written_back, the unknown one sends nothing after the lookup and reads writeback_failed naming the identificatie

#### Scenario: an anonymised copy goes back to a StUF-ZDS case system
- GIVEN a redacted document released for write-back to a StUF-ZDS destination
- WHEN the push runs
- THEN a `voegZaakdocumentToe` message with the title ending in "(geanonimiseerd)" is sent and the returned identificatie is written back
- @e2e exclude backend push; covered by PHPUnit against a recorded StUF answer

### Requirement: A delivery creates its document once and never updates it (REQ-CSD-003)

A document push MUST never update or replace an existing document in the case system. Before creating one it MUST reuse the document it already created for the same delivery, so a delivery that already holds a document address sends nothing.

#### Scenario: a delivery that already has its document is pushed again
- GIVEN a delivery whose contract already holds the document URL (ZGW) or identificatie (StUF-ZDS)
- WHEN the push runs again
- THEN nothing is sent to the case system and the delivery keeps its document
- @e2e exclude backend push; covered by PHPUnit (`testADeliveryWithADocumentSendsNothing` for ZGW and StUF-ZDS)
