# stuf-adapter Specification

## Purpose
Integriq speaks StUF-BG and StUF-ZKN 3.10 over SOAP: it answers inbound person and case queries, queries outside StUF services and maps their answers into OpenRegister, and authenticates with PKIoverheid mutual TLS or a WS-Security UsernameToken.

## Requirements

### Requirement: StUF-BG Inbound Person Query (npsLv01/npsLa01) (REQ-STUF-001)

The adapter MUST expose a SOAP endpoint that accepts StUF-BG 3.10 `npsLv01` (persoon opvragen) requests and returns `npsLa01` (persoon antwoord) responses with correctly formed StUF-BG XML. The endpoint is registered as an Integriq Endpoint entity of type "source" with targetType pointing to a SOAP handler. Incoming SOAP XML is parsed by a raw POST handler that extracts the SOAP action and delegates to the appropriate StUF message handler.

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Person query by BSN returns npsLa01
- **WHEN** the StUF-BG endpoint is registered in Integriq and a legacy application sends a `npsLv01` SOAP request with BSN `999993653`
- **THEN** the adapter extracts the BSN from the StUF-BG XML, queries OpenRegister for the matching person object (using the BRP schema), and returns a `npsLa01` SOAP response with the person's geslachtsnaam, voorvoegsel, voornamen, geboortedatum, and verblijfsadres
- @e2e exclude covered by `tests/Unit/Service/StUFXMLBuilderTest.php::testBuildNpsLa01ContainsPersonData` and `::testBuildNpsLa01ContainsCorrectNamespaces` (phpunit); the response builder, not the BSN lookup; backend behaviour with no browser surface

#### Scenario: Partial name query returns multiple records
- **WHEN** a `npsLv01` request queries by geslachtsnaam "Moulin" (partial match) and the adapter searches OpenRegister
- **THEN** it returns all matching persons in a multi-record `npsLa01` response, respecting the `maximumAantal` parameter if specified

#### Scenario: Scope element limits returned fields
- **WHEN** a `npsLv01` request includes a `scope` element requesting only BSN and naam fields and the adapter builds the response
- **THEN** only the requested fields are included in the `npsLa01` response, with unrequested fields omitted (not set to `geenWaarde`)
- @e2e exclude covered by `tests/Unit/Service/StUFXMLBuilderTest.php::testNpsLa01WithScopeFiltersFields` (phpunit); backend behaviour with no browser surface

#### Scenario: Unknown BSN returns empty response
- **WHEN** a `npsLv01` request specifies a BSN that does not exist in OpenRegister and the adapter searches
- **THEN** it returns an empty `npsLa01` response (zero records) with correct stuurgegevens but no error
- @e2e exclude covered in part by `tests/Unit/Service/StUFXMLBuilderTest.php::testBuildNpsLa01WithNoPersons` (phpunit); the empty response builder, not the search for an unknown BSN; backend behaviour with no browser surface

#### Scenario: Malformed request returns Fo01 fault
- **WHEN** a `npsLv01` request has malformed XML or missing required StUF elements and the adapter validates the request
- **THEN** it returns a StUF `Fo01` fault message with diagnostic information including the specific validation error
- @e2e exclude covered by `tests/Unit/Service/StUFXMLBuilderTest.php::testBuildFo01ProducesValidFault` and `tests/Unit/Service/StUFXMLBuilderFaultGoldenTest.php::testTheFaultsMatchTheRecording` (phpunit); the fault builder, not the request parsing; backend behaviour with no browser surface

### Requirement: StUF-BG Field Mapping (REQ-STUF-002)

The adapter MUST map StUF-BG person fields to OpenRegister object properties using configurable mapping objects. The default mapping covers the core BRP fields: `bsn` -> `burgerservicenummer`, `geslachtsnaam`, `voorvoegsel`, `voornamen`, `geboortedatum`, `verblijfsadres` (with sub-fields straatnaam, huisnummer, postcode, woonplaats). Mappings are stored as OpenRegister objects in a dedicated "stuf-mappings" schema.

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Default mapping produces correct StUF-BG XML
- **WHEN** the default BRP field mapping is loaded and an OpenRegister person object has `{"burgerservicenummer": "999993653", "geslachtsnaam": "Moulin", "voornamen": "Suzanne"}` and the adapter builds a `npsLa01` response
- **THEN** the XML contains `<inp.bsn>999993653</inp.bsn>`, `<geslachtsnaam>Moulin</geslachtsnaam>`, and `<voornamen>Suzanne</voornamen>` in the correct StUF-BG namespace
- @e2e exclude covered by `tests/Unit/Service/StUFFieldMapperTest.php::testMapPersonToStUF` and `::testMapPersonWithVerblijfsadres` (phpunit); backend behaviour with no browser surface

#### Scenario: Custom field name mapping is honored
- **WHEN** a municipality uses a custom field name "achternaam" instead of "geslachtsnaam" in their OpenRegister schema and updates the StUF-BG mapping to map `geslachtsnaam` -> `achternaam`
- **THEN** the adapter uses the custom mapping for all subsequent `npsLa01` responses
- @e2e exclude covered by `tests/Unit/Service/StUFFieldMapperTest.php::testCustomFieldMapping` (phpunit); backend behaviour with no browser surface

#### Scenario: Date transformed to StUF format
- **WHEN** an OpenRegister person has a geboortedatum stored in ISO 8601 format ("1990-05-15") and the adapter maps to StUF-BG
- **THEN** the date is transformed to StUF format `YYYYMMDD` ("19900515") using the date transformation rule
- @e2e exclude covered by `tests/Unit/Service/StUFFieldMapperTest.php::testIsoDateToStUF` and `::testInvalidIsoDateReturnsUnchanged` (phpunit); backend behaviour with no browser surface

#### Scenario: Nested address mapped into element hierarchy
- **WHEN** a person's verblijfsadres is stored as a nested object in OpenRegister and the adapter maps to StUF-BG
- **THEN** the nested fields are correctly placed into the StUF-BG `verblijfsadres` element hierarchy
- @e2e exclude covered by `tests/Unit/Service/StUFFieldMapperTest.php::testMapAddressToStUF` (phpunit); backend behaviour with no browser surface

### Requirement: StUF-BG Address Query (adrLv01/adrLa01) (REQ-STUF-004)

The adapter MUST expose `adrLv01` (adres opvragen) and `adrLa01` (adres antwoord) for BAG-adressen. Address queries search the BAG register in OpenRegister and return nummeraanduiding data in StUF-BG format.

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Address query by postcode and huisnummer
- **WHEN** a legacy application queries an address by postcode "1234AB" and huisnummer "10" and the adapter receives the `adrLv01` request
- **THEN** it queries the BAG schema in OpenRegister and returns an `adrLa01` response with the matching nummeraanduiding(en)
- @e2e exclude covered in part by `tests/Unit/Service/StUFXMLBuilderTest.php::testBuildAdrLa01ContainsAddressData` (phpunit); the response is built, the postcode and huisnummer lookup is not asserted; backend behaviour with no browser surface

#### Scenario: Query without huisnummer returns all matches
- **WHEN** the BAG register contains 3 addresses matching postcode "1234AB" and the query does not specify huisnummer
- **THEN** all 3 addresses are returned in the `adrLa01` response

#### Scenario: No matching address returns empty response
- **WHEN** the BAG register has no matching address and the query is processed
- **THEN** an empty `adrLa01` response is returned

### Requirement: StUF-BG Outbound Query (Integriq Queries Legacy Source) (REQ-STUF-010)

The adapter MUST support querying external StUF-BG services via SOAP and mapping the responses to OpenRegister objects. Outbound queries use the existing SOAPService (`lib/Service/SOAPService.php`) to send `npsLv01` SOAP requests and parse `npsLa01` responses into JSON objects. The parsed data is stored in OpenRegister via the SynchronizationService.

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Outbound person query routes through SOAPService
- **WHEN** a StUF-BG source is configured in Integriq with WSDL URL and endpoint and a workflow requests person data by BSN
- **THEN** CallService routes the request to SOAPService, which sends a `npsLv01` SOAP request, parses the `npsLa01` XML response, and returns a JSON object with mapped person fields

#### Scenario: Fault response mapped to CallLog status
- **WHEN** the external StUF-BG service returns a `Fo01` fault message and the adapter processes the response
- **THEN** the SOAP fault is mapped to a CallLog entry with HTTP-equivalent status (e.g., Fo01 "not found" -> 404, Fo01 "unauthorized" -> 401) and descriptive error details

#### Scenario: Multiple records extracted as separate objects
- **WHEN** the external StUF-BG service returns multiple person records and the adapter processes the response
- **THEN** each person is extracted as a separate JSON object and can be stored as individual OpenRegister objects via SynchronizationService

#### Scenario: Nightly synchronization with change detection
- **WHEN** a StUF-BG synchronization is configured to pull person data nightly and the sync job runs
- **THEN** SynchronizationService queries the external StUF source, maps responses to OpenRegister objects using the configured field mapping, and creates/updates records with change detection

### Requirement: PKIoverheid mTLS Authentication (REQ-STUF-011)

The adapter MUST support certificate-based mutual TLS authentication for StUF endpoints.
This leverages the existing CallService certificate handling: `getCertificate()` writes
client certificates and SSL keys to temporary files, the SOAP/HTTP request uses them for
mTLS, and `removeFiles()` cleans up after the request. **This behavior MUST be proven by
PHPUnit tests** — a security-relevant authentication path MUST NOT ship with zero test
coverage.

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Client certificate used for mTLS request

- **WHEN** a StUF source is configured with a PKIoverheid client certificate and private
  key and the adapter makes a SOAP request
- **THEN** CallService writes the certificate to a temporary file, passes it to the
  Guzzle/SOAPService client for mTLS, and removes the file after the response
- **AND** a PHPUnit test asserts the temp-file write/passthrough/cleanup sequence

#### Scenario: Escaped newlines in PEM converted correctly

- **WHEN** the PKIoverheid certificate is stored as a PEM string in the Source
  configuration containing escaped newlines (`\n`) and CallService writes the certificate
- **THEN** escaped newlines are converted to actual newlines (existing `writeFile()`
  behavior) ensuring the certificate is valid
- **AND** a PHPUnit test asserts the converted PEM content byte-for-byte

#### Scenario: Expired certificate fails with diagnostic

- **WHEN** the certificate has expired and the adapter attempts a connection
- **THEN** the mTLS handshake fails, a descriptive error is logged in CallLog, and the
  Source status is updated to indicate certificate expiry
- **AND** `@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI`

### Requirement: WS-Security UsernameToken Authentication (REQ-STUF-012)

The adapter MUST support WS-Security UsernameToken authentication for StUF endpoints.
This adds a SOAP header with username and password (optionally with nonce and timestamp)
to outbound SOAP requests. The authentication method is configured as a new auth type in
AuthenticationService. **This behavior MUST be proven by PHPUnit tests**, including an
exact assertion of the `PasswordDigest` hash formula (not merely that a header exists).

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: UsernameToken header added to SOAP request

- **WHEN** a StUF source is configured with WS-Security authentication (username +
  password) and the adapter sends a SOAP request
- **THEN** the SOAP envelope includes a `wsse:Security` header with `wsse:UsernameToken`,
  `wsse:Username`, and `wsse:Password` elements
- **AND** a PHPUnit test asserts the header structure and element values

#### Scenario: PasswordDigest hashing applied

- **WHEN** WS-Security with PasswordDigest is configured and the adapter builds the
  security header
- **THEN** the password is hashed as `Base64(SHA1(Nonce + Created + Password))` per the
  WS-Security UsernameToken 1.0 profile
- **AND** a PHPUnit test asserts the computed digest against a hand-computed fixture
  value (not just presence of a non-empty string)

#### Scenario: PasswordText included as plaintext

- **WHEN** WS-Security with PasswordText is configured and the adapter builds the
  security header
- **THEN** the password is included as plaintext in the UsernameToken (suitable only
  over TLS)
- **AND** a PHPUnit test asserts the plaintext value is present unmodified

### Requirement: StUF-ZKN Inbound Zaak Management (zakLk01/zakLv01) (REQ-STUF-020)

The adapter MUST expose SOAP endpoints for StUF-ZKN 3.10 zaak operations: `zakLk01` (zaak aanmaken/bijwerken) for creating or updating zaken, and `zakLv01`/`zakLa01` (zaak opvragen) for retrieving zaak data including related documenten and statussen. The adapter maps StUF-ZKN zaak fields to Procest zaak objects in OpenRegister.

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Create zaak from zakLk01 returns Bv03
- **WHEN** a legacy formulierensysteem sends a StUF-ZKN `zakLk01` message to create a new zaak and the adapter receives the SOAP request
- **THEN** it maps the StUF fields (zaakidentificatie, omschrijving, startdatum, zaaktype, status) to OpenRegister properties, creates the zaak object in Procest's register, and returns a `Bv03` bevestiging message with the zaakidentificatie

#### Scenario: Update existing zaak via zakLk01
- **WHEN** a legacy system sends a `zakLk01` with an existing zaakidentificatie and the adapter receives the update message
- **THEN** it finds the existing zaak in OpenRegister, updates the modified fields, and returns a `Bv03` bevestiging

#### Scenario: Retrieve zaak with statussen and documenten
- **WHEN** a legacy application sends a `zakLv01` request for zaak "ZAAK-2024-001" and the adapter processes the query
- **THEN** it retrieves the zaak from OpenRegister with its statussen and linked documenten, and returns a `zakLa01` response with the complete zaak data in StUF-ZKN format

#### Scenario: Invalid zakLk01 returns Fo03
- **WHEN** the `zakLk01` message contains invalid data (e.g., missing required zaaktype) and validation fails
- **THEN** the adapter returns a `Fo03` foutmelding with the specific validation error
- @e2e exclude covered by `tests/Unit/Service/StUFXMLBuilderTest.php::testBuildFo03ProducesValidFault` (phpunit); the fault builder, not the validation of the zakLk01; backend behaviour with no browser surface

#### Scenario: Query by zaaktype and date range
- **WHEN** a `zakLv01` request queries by zaaktype and date range and the adapter processes the query
- **THEN** it filters OpenRegister objects by the zaaktype and startdatum range and returns matching zaken in the `zakLa01` response

### Requirement: StUF-ZKN Document Linking (edcLk01) (REQ-STUF-022)

The adapter MUST support `edcLk01` (document koppelen aan zaak) messages for document management via StUF-ZKN. This builds on the existing edcLk01 handling in SOAPService which already detects `body['edcLk01']['object']['inhoud']` and base64-decodes document content.

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Base64 document decoded and stored
- **WHEN** a legacy DMS sends an `edcLk01` message with a base64-encoded PDF document and the adapter processes the message
- **THEN** the document content is base64-decoded (using the existing SOAPService logic at lines 224-232), stored in Nextcloud Files, and linked to the referenced zaak

#### Scenario: Document metadata stored alongside content
- **WHEN** an `edcLk01` message contains document metadata (titel, auteur, creatiedatum, vertrouwelijkheidaanduiding) and the adapter processes the message
- **THEN** the metadata is stored alongside the document in Nextcloud Files and linked as zaak-document properties

#### Scenario: edcLk01 for missing zaak returns Fo03
- **WHEN** an `edcLk01` references a zaak that does not exist and the adapter validates the reference
- **THEN** it returns a `Fo03` fault message indicating the zaak was not found

### Requirement: StUF-ZKN Outbound Zaak Query (REQ-STUF-030)

The adapter MUST support querying external StUF-ZKN services for zaak data and mapping responses to OpenRegister objects. This enables data import from legacy zaaksystemen during migration. The adapter sends `zakLv01` SOAP requests and parses `zakLa01` responses.

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Migration query by zaaktype maps to objects
- **WHEN** a legacy zaaksysteem is configured as a StUF-ZKN source and a migration workflow queries for all zaken of type "Omgevingsvergunning"
- **THEN** the adapter sends a `zakLv01` with zaaktype filter, parses the `zakLa01` response, and maps each zaak to an OpenRegister object

#### Scenario: genereerZaakIdentificatie precedes zakLk01
- **WHEN** the legacy system supports `genereerZaakIdentificatie` and a workflow needs to create a zaak in the legacy system
- **THEN** the adapter first requests a zaak ID via `genereerZaakIdentificatie` and uses it in the subsequent `zakLk01`

#### Scenario: Linked document references stored as eigenschappen
- **WHEN** the `zakLa01` response includes linked document references and the adapter processes the zaak data
- **THEN** document references are stored as zaak-eigenschappen with their StUF document IDs, enabling subsequent `edcLv01` retrieval

### Requirement: WSDL and XSD Bundling (REQ-STUF-040)

The adapter MUST bundle WSDL files for StUF-BG 3.10 and StUF-ZKN 3.10 with the app. The WSDL files are used both for outbound SOAP client setup (SOAPService engine configuration) and for inbound request validation. The XSD schemas are used for XML validation of outbound messages.

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: WSDL files present in app directory
- **WHEN** the adapter is installed and a developer inspects the app directory
- **THEN** WSDL files are present at `lib/StUF/wsdl/stuf-bg-3.10.wsdl` and `lib/StUF/wsdl/stuf-zkn-3.10.wsdl` along with their XSD dependencies

#### Scenario: Bundled WSDL used when no external URL configured
- **WHEN** a StUF-BG source is configured and SOAPService.setupEngine() initializes the SOAP client
- **THEN** the bundled WSDL is used if no external WSDL URL is specified in the Source configuration

#### Scenario: Extended WSDL URL overrides bundled version
- **WHEN** a municipality uses StUF-ZKN 3.10e (extended version) and configures the source
- **THEN** they can specify the extended WSDL URL in the Source configuration, overriding the bundled 3.10 version

### Requirement: XML Namespace Handling (REQ-STUF-041)

The adapter MUST correctly handle XML namespaces for `StUF`, `BG`, `ZKN`, `xsi`, and `gml` in all generated SOAP messages. Namespace prefixes and URIs must match the StUF-BG and StUF-ZKN schema definitions exactly, as legacy systems are strict about namespace validation.

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Correct namespace declarations in npsLa01
- **WHEN** the adapter generates a `npsLa01` response and the XML is built
- **THEN** it includes the correct namespace declarations: `xmlns:StUF="http://www.egem.nl/StUF/StUF0301"`, `xmlns:BG="http://www.egem.nl/StUF/sector/bg/0310"`, etc.
- @e2e exclude covered by `tests/Unit/Service/StUFXMLBuilderTest.php::testBuildNpsLa01ContainsCorrectNamespaces` and `::testEveryMessageIsWellFormedXml` (phpunit); backend behaviour with no browser surface

#### Scenario: Response validates against StUF XSD
- **WHEN** a legacy consumer validates responses against the StUF XSD and the adapter sends a response
- **THEN** the XML validates against the schema with zero namespace errors

#### Scenario: Non-standard prefix resolved by URI
- **WHEN** the adapter processes an incoming message with a non-standard namespace prefix and it parses the XML
- **THEN** it resolves elements by namespace URI (not prefix) ensuring interoperability with different StUF implementations
- @e2e exclude covered in part by `tests/Unit/Service/StufNamespaceHintGoldenTest.php::testTheUriAHintResolvesTo` (phpunit); backend behaviour with no browser surface

### Requirement: Stuurgegevens Population (REQ-STUF-042)

The adapter MUST correctly populate StUF `stuurgegevens` on all outbound messages. Stuurgegevens include: `zender` (with organisatie code and applicatie naam), `ontvanger` (from the configured target), `referentienummer` (unique message ID), `tijdstipBericht` (timestamp), and `crossRefnummer` (referencing the inbound message for responses).

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Response stuurgegevens reference inbound request
- **WHEN** the adapter sends a `npsLa01` response to an inbound `npsLv01` request and stuurgegevens are populated
- **THEN** `zender` contains the adapter's OIN and application name, `ontvanger` contains the requesting system's code (from the request's zender), `referentienummer` is a unique UUID, `tijdstipBericht` is the current datetime in StUF format, and `crossRefnummer` is the request's referentienummer
- @e2e exclude covered in part by `tests/Unit/Service/StUFXMLBuilderTest.php::testStuurgegevensArePopulated` and `tests/Unit/Service/StufZkn/ReplyStuurgegevensTest.php::testOrganisationsAreKeyedBySenderAndReceiver` (phpunit); backend behaviour with no browser surface

#### Scenario: Outbound query stuurgegevens use Source config
- **WHEN** the adapter sends an outbound `npsLv01` query to a BRP system and stuurgegevens are populated
- **THEN** `zender` contains the municipality's OIN (from Source configuration) and `ontvanger` contains the BRP system's code

#### Scenario: Missing zender config blocks message
- **WHEN** the configured zender code is missing in the Source settings and the adapter attempts to send a message
- **THEN** it returns an error indicating that StUF stuurgegevens configuration is incomplete, preventing malformed messages

### Requirement: noValue Attribute Handling (REQ-STUF-043)

The adapter MUST handle StUF `noValue` attribute semantics correctly. The StUF standard defines four noValue indicators: `geenWaarde` (empty by design), `nietOndersteund` (field not supported), `waardeOnbekend` (value unknown), and `vastgesteldOnbekend` (officially determined as unknown). These are represented as `StUF:noValue` attributes on XML elements.

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Explicit null mapped to geenWaarde
- **WHEN** an OpenRegister person object has an explicit null value for `voorvoegsel` (not applicable for this person) and the adapter generates StUF-BG XML
- **THEN** the `voorvoegsel` element includes `StUF:noValue="geenWaarde"` with empty content

#### Scenario: waardeOnbekend stored with annotation
- **WHEN** the adapter receives a StUF-BG response with `geboortedatum StUF:noValue="waardeOnbekend"` and it maps to an OpenRegister object
- **THEN** the field is stored as null with a metadata annotation indicating "waardeOnbekend"

#### Scenario: nietOndersteund field omitted on map
- **WHEN** the adapter receives a StUF field with `noValue="nietOndersteund"` and maps to OpenRegister
- **THEN** the field is omitted from the stored object (not supported by the source system)

#### Scenario: Scope-excluded field omitted from XML
- **WHEN** the scope element in a `npsLv01` request does not include a specific field and building the response
- **THEN** that field is excluded entirely from the XML (different from `noValue` which explicitly communicates absence)

### Requirement: Configurable Field Mapping (REQ-STUF-050)

The adapter MUST provide configurable field mappings between StUF XML paths and OpenRegister object properties, stored as mapping objects in OpenRegister. Default mappings for BRP-personen (StUF-BG) and ZGW-zaken (StUF-ZKN) are pre-seeded. Custom mappings can be added for municipality-specific StUF extensions.

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Default mapping entries inspectable
- **WHEN** the default StUF-BG person mapping is loaded and a developer inspects the mapping in OpenRegister
- **THEN** it contains entries like `{"stufPath": "inp.bsn", "registerProperty": "burgerservicenummer", "direction": "bidirectional", "transformation": null}` for each mapped field

#### Scenario: Custom extension field included both directions
- **WHEN** a municipality has a custom StUF extension adding a "klantbeeld-id" field and the admin adds a custom mapping entry
- **THEN** the adapter includes this field in both inbound and outbound StUF messages

#### Scenario: Date transformation applied both directions
- **WHEN** the mapping includes a date transformation (StUF `YYYYMMDD` to ISO 8601) and the adapter maps a geboortedatum field
- **THEN** the value is transformed in both directions: "19900515" (StUF) <-> "1990-05-15" (OpenRegister)

#### Scenario: inbound-only mapping excluded from responses
- **WHEN** a mapping entry has direction "inbound-only" and the adapter processes an inbound StUF message
- **THEN** the field is mapped from StUF to OpenRegister but is NOT included when generating outbound StUF responses

#### Scenario: ZGW-zaak mapping applied on zakLk01
- **WHEN** the default ZGW-zaak mapping is loaded and a `zakLk01` message arrives
- **THEN** StUF-ZKN fields (zaakidentificatie, omschrijving, startdatum, einddatum, zaaktype, status) are mapped to their OpenRegister equivalents using the pre-seeded mapping

### Requirement: Value Transformations (REQ-STUF-053)

The adapter MUST support value transformations in field mappings: date format conversion (StUF `YYYYMMDD` to ISO 8601), code list lookups (e.g., geslachtsaanduiding "M"/"V"/"O" to full text), and string concatenation (combining voorvoegsel + geslachtsnaam).

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Date transformation to ISO 8601
- **WHEN** a date transformation is configured for geboortedatum and the adapter maps StUF "19900515" to OpenRegister
- **THEN** the stored value is the date "1990-05-15" in ISO 8601 format, the form the person schemas' `format: date` (JSON Schema) and `xs:date` (XSD) expect for geboortedatum
- @e2e exclude covered by `tests/Unit/Service/StUFFieldMapperTest.php::testStufDateToISO` and `::testInvalidStUFDateReturnsUnchanged` (phpunit); backend behaviour with no browser surface

#### Scenario: Code list lookup both directions
- **WHEN** a code list transformation maps geslachtsaanduiding and StUF sends "V"
- **THEN** the OpenRegister object stores "vrouw", and vice versa for outbound messages

#### Scenario: Concatenation combines name parts
- **WHEN** a concatenation transformation combines voorvoegsel and geslachtsnaam and the adapter maps to a "volledige_naam" field
- **THEN** it produces "van Moulin" from voorvoegsel "van" and geslachtsnaam "Moulin", handling missing voorvoegsel gracefully

### Requirement: Integriq Source Registration (REQ-STUF-060)

The adapter MUST be registered as an Integriq source type, configurable via the connector UI. Connection settings include endpoint URL, authentication method (mTLS or WS-Security), certificates, and zender/ontvanger codes. The source supports health checks validating connectivity and authentication against the StUF endpoint.

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Create StUF source with SOAP type
- **WHEN** an administrator creates a new StUF source and selects type "soap" and configures WSDL URL, mTLS certificate, and stuurgegevens codes
- **THEN** the Source entity is created with StUF-specific configuration in the `configuration` JSON field

#### Scenario: Connectivity test reports result
- **WHEN** a StUF source is configured and the administrator tests connectivity
- **THEN** the adapter sends a minimal SOAP request (e.g., a ping or capability query) and reports success/failure with diagnostic details

#### Scenario: WS-Security headers added automatically
- **WHEN** a StUF source is configured with WS-Security and an n8n workflow queries the source
- **THEN** the WS-Security headers are automatically added to the SOAP envelope by AuthenticationService

#### Scenario: Health check surfaces SSL error detail
- **WHEN** a StUF source health check detects an SSL handshake failure and the health check result is displayed
- **THEN** it includes the specific SSL error (e.g., certificate expired, CN mismatch) to help diagnose the issue

### Requirement: Scenario-Level Test Traceability

Every `#### Scenario:` in this capability MUST carry either an `@e2e` reference to a
browser test, or a reason-bearing `@e2e exclude <reason>` line, so gate-19 can trace
spec coverage without inventing a browser test for a backend-only SOAP/XML adapter.

@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI

#### Scenario: Backend-only scenario carries an exclude reason

- GIVEN a scenario describes SOAP/XML wire behavior with no Vue UI surface
- WHEN the scenario is reviewed for e2e traceability
- THEN it MUST carry `@e2e exclude backend StUF-BG/StUF-ZKN integration — covered by PHPUnit, not browser UI`
