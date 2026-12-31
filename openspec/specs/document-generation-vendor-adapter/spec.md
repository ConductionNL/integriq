# document-generation-vendor-adapter Specification

## Purpose
One provider seam for vendor document generation, SmartDocuments and
Xential first, behind filinq's one document channel (ADR-075). Filinq asks
for a render through a typed event; integriq tracks the job, resolves
credentials by reference and announces the result. Requested by the
dossiq competitor analysis, register row 12.11.

## Requirements

### Requirement: One provider seam with log, SmartDocuments and Xential bindings (REQ-DGV-001)

Integriq MUST define `DocumentGenerationProviderInterface` with
`getProviderId()`, `getConfigSchema()`, `listTemplates()`, `render()`,
`status()` and `fetch()`, resolved by `providerId` from the source
configuration, with a `log` binding, a `smartdocuments` REST binding and
a `xential` REST binding. A vendor binding MUST refuse activation without
a `credentialRef` and MUST say so.

#### Scenario: A source without credentials cannot activate
- GIVEN a document generation source with `providerId = smartdocuments` and no `credentialRef`
- WHEN an operator activates it
- THEN activation is refused with a message naming the credential reference
- e2e: `tests/e2e/document-generation-source.spec.ts`

#### Scenario: The log binding answers a placeholder
- GIVEN a source with `providerId = log`
- WHEN a render is requested
- THEN a one-page PDF naming the template id and the data hash is returned and the job is `rendered`
- @e2e exclude covered by `tests/Unit/Service/DocumentGeneration/DocumentGenerationProviderRegistryTest.php::testTheLogBindingRendersAPlaceholderNamingTheTemplateAndTheHash` (phpunit); the log binding's render answers status rendered and the fetched document starts with a %PDF- header and names the template id and the sha256 data hash

### Requirement: A render is a typed command with a tracked job (REQ-DGV-002)

Integriq MUST handle `DocumentRenderRequestedEvent` by creating a
`documentGenerationJob` (`sourceId`, `providerId`, `templateId`,
`dataHash`, `requestedBy`, lifecycle `queued`, `rendered`, `failed`),
calling the source's provider, and answering the result slot with the job
id or a structured refusal. The job MUST NOT store the data. Every
terminal state MUST dispatch `DocumentRenderedEvent` with the job id,
`requestedBy` and the result file reference or the error. A `rendered`
outcome MUST carry the fetched document on the event (`getDocument()`), so
the requesting app can file it; the job keeps only its length
(`documentBytes`).

#### Scenario: filinq renders a beschikking through SmartDocuments
- GIVEN filinq dispatches `DocumentRenderRequestedEvent` for a template on a mock-mode SmartDocuments source
- WHEN integriq handles it
- THEN a job in `queued` exists with the data hash and no data, the result slot carries its id, and a later status poll moves it to `rendered` and dispatches `DocumentRenderedEvent` with the file reference and the fetched document
- @e2e exclude covered by `tests/Unit/EventListener/DocumentRenderRequestedListenerTest.php::testATakenRenderWritesTheJobIdBack` and `tests/Unit/Service/DocumentGeneration/DocumentGenerationServiceTest.php::testAQueuedRenderIsSettledByALaterPoll` (phpunit); the listener hands the request to the service and writes the job id into the event's result slot; a render the vendor queues is stored as a queued job with the data hash and no data, and a later poll moves it to rendered and dispatches one DocumentRenderedEvent with the file reference and the fetched document

#### Scenario: A vendor error keeps the job and names the cause
- GIVEN the provider answers an error
- WHEN the render runs
- THEN the job is `failed` with `lastError` set and `DocumentRenderedEvent` carries the failure
- @e2e exclude covered by `tests/Unit/Service/DocumentGeneration/DocumentGenerationServiceTest.php::testARefusalIsRecordedWithItsReasonAndAnnounced` (phpunit); a vendor refusal leaves the job failed with lastError and dispatches one DocumentRenderedEvent with status failed

### Requirement: Credentials are resolved by reference, never passed by value (REQ-DGV-003)

A vendor binding MUST resolve its API key or certificate through the
OpenRegister credential broker from the source's `credentialRef` at call
time. No credential MUST appear in a method argument, a log line, the
job object or the source page.

#### Scenario: A render with a credential reference
- GIVEN a source with a `credentialRef`
- WHEN a render runs
- THEN the material is resolved inside integriq and no key appears in any call argument or log line
- @e2e exclude covered by `tests/Unit/Service/DocumentGeneration/RenderCredentialReferenceTest.php::testARenderCarriesTheReferenceAndNoKeyInCallOrLog` (phpunit: a render through the Xential and SmartDocuments bindings, answered and unreachable, hands the broker the credential reference and the render body only, sets no Authorization header, and leaves no credential material in any call argument or log line); the broker's own resolution of the material is covered by its tests, not here

### Requirement: Templates are listed from the vendor, not copied (REQ-DGV-004)

`listTemplates()` MUST return the vendor's template ids and names for a
source, and integriq MUST NOT store a copy of a vendor template. The
source page MUST show the list so an operator can hand a template id to
filinq's template admin.

#### Scenario: The operator sees the vendor's templates
- GIVEN a mock-mode Xential source with three templates
- WHEN the operator opens the source page
- THEN the three templates are listed with their ids and none is stored as an integriq object
- e2e: `tests/e2e/document-generation-source.spec.ts`

### Requirement: The bindings are catalog entries (REQ-DGV-005)

Integriq MUST seed `adapter:smartdocuments` and `adapter:xential` as
`catalog_item` objects in category "Document generation" with `mechanism:
mock-seeded`, dormant until a source is instantiated, following
`connector-catalog` REQ-001 and REQ-002.

#### Scenario: The catalog lists both vendors dormant
- GIVEN a fresh install
- WHEN an operator opens the Catalog page and filters on "Document generation"
- THEN both cards render with status "dormant"
- e2e: `tests/e2e/connector-catalog.spec.ts`

### Requirement: Document generation is for administrators and the document generation group (REQ-DGV-006)
A `documentGenerationJob` MUST be created, read and updated only by an administrator or a member of the `documentgeneratie` group, and deleted only by an administrator. The ProvisionIntakeGroups repair step MUST create the group. A render request MUST be created under the requester's rights. The status sweep MUST read the queued jobs as the engine, and an update of an existing job MUST be written as the engine, because the sweep runs without a session. Decided by Ruben on 2026-12-08 (integriq#2126, #2105).

#### Scenario: An account outside the group cannot read a job
- GIVEN a `documentGenerationJob` created by a member of `documentgeneratie`
- WHEN a signed-in account outside the group lists `documentGenerationJob` objects
- THEN the job is not returned
- @e2e exclude covered by `tests/Unit/Settings/SchemaAuthorizationRatchetTest.php::testDocumentGenerationIsForTheGroupOnly` (phpunit); the effective register gives documentGenerationJob read (and create, update) to the documentgeneratie group only, so OpenRegister's schema RBAC leaves a job out of a list by an account outside it; register configuration with no browser surface

#### Scenario: The status sweep still settles queued jobs
- GIVEN a queued job and no session
- WHEN DocumentGenerationStatusJob runs
- THEN it reads the job with `_rbac: false` and writes the outcome
- @e2e exclude background job, covered by PHPUnit
