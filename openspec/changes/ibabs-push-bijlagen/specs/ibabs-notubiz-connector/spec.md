# ibabs-notubiz-connector delta

## MODIFIED Requirements

### Requirement: Collegevoorstel Push to iBabs (REQ-RIS-002)

The connector MUST push a collegevoorstel (advies document plus bijlagen) from Procest to iBabs as a vergaderstuk. The push reads the voorstel document from Nextcloud Files, converts it to PDF if needed through Nextcloud's document conversion, and uploads it to iBabs with metadata (onderwerp, portefeuillehouder, zaaktype).

#### Scenario: Convert DOCX to PDF before push
- **WHEN** the voorstel document is a DOCX file and the connector prepares the push
- **THEN** the DOCX is converted to PDF before uploading to iBabs
- @e2e exclude covered by `tests/Unit/Service/IBabsConnectorServiceTest.php::testADocxVoorstelIsUploadedAsPdf` and `tests/Unit/Service/ProposalDocumentsTest.php::testADocxFileIsConvertedToPdf` (phpunit); backend behaviour with no browser surface

#### Scenario: Upload bijlagen linked to vergaderstuk
- **WHEN** the zaak has 3 bijlagen (advies, tekening, financieel overzicht) and the connector pushes the voorstel
- **THEN** all bijlagen are uploaded to iBabs linked to the same vergaderstuk
- @e2e exclude covered by `tests/Unit/Service/IBabsConnectorServiceTest.php::testPushUploadsEachBijlageToTheSameVergaderstuk` (phpunit); backend behaviour with no browser surface

#### Scenario: A document that cannot be read or converted sends nothing
- **WHEN** the voorstel is a DOCX that cannot be converted, or a document entry names no file
- **THEN** the push fails with a message naming the document and no call is made to iBabs
- @e2e exclude covered by `tests/Unit/Service/IBabsConnectorServiceTest.php::testAnUnconvertibleDocxVoorstelSendsNothing` (phpunit); backend behaviour with no browser surface
