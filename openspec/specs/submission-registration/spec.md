# submission-registration Specification

## Purpose

Portaliq's change gives a form binding a `delivery` with target kinds `caseType`, `email` and `integriq` (`{ "kind": "integriq", "source": "<connection id>" }`), with rules that pick a target from the answers. Its proposal says: "integriq owns the external registration targets (ZGW, Objects API, StUF-ZDS, JSON). Portaliq hands over the submission and the named connection; it builds no ZGW or StUF client (ADR-022)." The PtFormSettings board draws it on the "Doorsturen" tab.

Open Formulieren 4.0.1 has a registration backend per form: `zgw_apis`, `objects_api`, `stuf_zds_create_zaak`, `json_dump` and `email` (`src/openforms/registrations/contrib/`). Many municipalities run their case handling in a system that only speaks one of these.

What integriq has today:

- The ZGW connector sets (`zgw-connectors-for-dossiq`) and the document push with chunked upload (`connectors-case-system-document-delivery`), both open changes.
- A StUF-ZKN client with mTLS (`lib/Service/StufZkn/StufZknClient.php`) that sends `zakLk01`, and the document message `voegZaakdocumentToe` once `connectors-case-system-document-delivery` lands.
- No command another app can call to create a case, an object or a record from one submission.

Archived from the `form-submission-registration-targets` change.

## Requirements

### Requirement: An administrator defines a registration target of one of four kinds (REQ-SREG-001)

Integriq MUST store a registration target as a `registrationTarget` object of kind `zgw`, `objects-api`, `stuf-zds` or `json`, with its sources, a mapping from the hand-over to the outside shape, the settings of its kind and the apps allowed to use it. Only administrators MUST be able to read or change a target. Integriq MUST answer `GET /api/registration-targets?app={app}` for a signed-in user with the enabled targets that app may use, projected to slug, title and kind.

#### Scenario: an administrator adds the municipality's case system
@e2e tests/e2e/registration-targets.spec.ts
- **WHEN** an administrator creates target `zaaksysteem-milieu` of kind `zgw` with the Zaken and Documenten sources, a case type url and the RSIN
- **THEN** the target is stored and portaliq's "Doorsturen" picker lists it by title and kind

#### Scenario: the list hides how a target is reached
@e2e tests/e2e/registration-targets.spec.ts
- **WHEN** a signed-in user asks for the targets of `portaliq`
- **THEN** the answer carries slug, title and kind only, without sources or settings

### Requirement: An app registers a submission through one typed command (REQ-SREG-002)

Integriq MUST offer `OCA\Integriq\Event\SubmissionRegistrationRequestedEvent` carrying the calling app, a target slug and a hand-over of the submission (reference, form, applicant, answers with field metadata, PDF and attachments as file ids). The listener MUST register the submission at the target and MUST answer `externalReference` and `externalUrl`, or a refusal with a code and a `retryable` flag. It MUST NOT throw to the caller, and it MUST refuse an app outside the target's `allowedApps`.

#### Scenario: a Woo request becomes a case in a ZGW case system
- **WHEN** portaliq hands over submission `OF-7Q2K` to target `zaaksysteem-milieu` of kind `zgw`
- **THEN** integriq creates a case of the configured case type, an initiator role with the applicant's BSN, an informatieobject for the PDF and one per attachment, each linked to the case
- **AND** the answer carries the case identificatie as `externalReference`
- @e2e exclude covered by `tests/Unit/Service/Registration/ZgwRegistrationLegTest.php::testTwoAttachmentsMakeThreeDocumentsAndThreeLinksAfterTheCaseAndRole` and `::testACaseAndItsInitiatorAreCreatedInThatOrder` (phpunit); the case, the initiator role with the applicant's BSN, one informatieobject per file and its link to the case are posted in that order, and the result carries the case identificatie as `externalReference`

#### Scenario: a request lands as an object in the Objects API
- **WHEN** portaliq hands over a submission to a target of kind `objects-api`
- **THEN** integriq creates one object of the configured object type and version whose `record.data` is the mapped submission
- @e2e exclude covered by `tests/Unit/Service/Registration/ObjectsApiRegistrationLegTest.php::testOneObjectIsPostedWithTheTypeVersionAndMappedData` (phpunit); one POST /objects carries the configured type, record.typeVersion and the mapped data as record.data

#### Scenario: a request becomes a case in a StUF-ZDS case system
- **WHEN** portaliq hands over a submission to a target of kind `stuf-zds`
- **THEN** integriq asks a case identification, sends `creeerZaak_ZakLk01` with the applicant as initiator, and sends `voegZaakdocumentToe_Lk01` for the PDF and each attachment
- @e2e exclude backend SOAP exchange; covered by PHPUnit with recorded StUF answers

#### Scenario: a request is posted as JSON
- **WHEN** portaliq hands over a submission to a target of kind `json` with a JSON Schema
- **THEN** integriq posts the mapped body once, after checking it against the schema
- **AND** a body that does not match is refused as `mapping-failed` with `retryable` false and nothing is posted
- @e2e exclude covered by `tests/Unit/Service/Registration/JsonRegistrationLegTest.php::testABodyThatDoesNotMatchIsRefusedWithoutAPost` (phpunit); a body that does not match the schema is mapping-failed, not retryable, and nothing is posted (a matching body is posted once: testAMatchingBodyIsPostedOnce)

#### Scenario: the case system is down
- **WHEN** the outside system answers 503
- **THEN** the refusal is `source-unavailable` with `retryable` true, which portaliq's retry picks up
- @e2e exclude covered by `tests/Unit/Service/Registration/JsonRegistrationLegTest.php::testTheOutsideStatusDecidesRetry` (phpunit); an outside 503 is source-unavailable and retryable

### Requirement: A submission is registered once (REQ-SREG-003)

Integriq MUST record each registration by target and submission reference with the steps already done. A repeated hand-over of a submission whose registration is done MUST answer the stored result without an outside call. A repeated hand-over of a registration that stopped halfway MUST resume after the last completed step and MUST NOT create a case, object or document a second time.

#### Scenario: portaliq retries after a timeout
- **WHEN** the first hand-over created the ZGW case and timed out before the documents, and portaliq hands the submission over again
- **THEN** integriq reuses the case, creates only the missing documents, and answers the same `externalReference`
- @e2e exclude covered by `tests/Unit/Service/Registration/ZgwRegistrationLegTest.php::testAResumedRegistrationCreatesOnlyTheMissingDocuments` (phpunit); with the zaak and one document already recorded the leg creates only the missing document and link and answers the same ZAAK-1

#### Scenario: a repeat after success
- **WHEN** a submission whose registration is done is handed over again
- **THEN** the stored result is answered and no outside call is made
- @e2e exclude covered by `tests/Unit/Service/Registration/RegistrationServiceTest.php::testARepeatAfterSuccessAnswersTheStoredResultWithoutAnOutsideCall` (phpunit); a done record is answered from the store; no mapping, no leg call, no record write

