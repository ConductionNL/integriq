# open-formulieren-intake Specification

## Purpose
Open Formulieren sends each submitted form to integriq as a signed webhook. Integriq checks the signature, maps the answers onto the case contract per form, creates the case in the same request, through OpenRegister's form submit and as the account an administrator chose for the connection, after checking that account may create in each enabled mapping's destination schema. Nothing is staged for later processing.

## Requirements

### Requirement: Signed inbound submission webhook (REQ-001)

Integriq MUST expose `POST /api/open-formulieren/submissions` as a `#[PublicPage]` endpoint (no Nextcloud session) gated by HMAC verification via the existing `WebhookSignatureService`. The shared secret, scheme, header and tolerance MUST come from the `authorizationConfiguration` of the instance's one `open-formulieren` consumer, read as an engine read of admin configuration. A missing or invalid signature MUST return 401 with an undifferentiated error body before any state change. A missing or ambiguous connection MUST return 503 with error `openformulieren_connection_not_configured` before any state change, so the sender delivers again.

#### Scenario: Valid signature is accepted

- GIVEN an `open-formulieren` consumer with a configured secret and a usable account
- WHEN a submission POST arrives with a valid HMAC signature over the exact raw body bytes
- THEN the request is accepted and processing proceeds as that account
- @e2e exclude backend HMAC verification: covered by PHPUnit and the live proof, a browser cannot sign a webhook

#### Scenario: Invalid signature is rejected

- GIVEN an `open-formulieren` consumer with a configured secret
- WHEN a submission POST arrives with a signature computed against a different secret
- THEN the endpoint returns HTTP 401 with no state change and no submission record is created
- @e2e exclude backend HMAC verification: covered by PHPUnit

#### Scenario: Missing signature is rejected

- GIVEN an `open-formulieren` consumer with a configured secret
- WHEN a submission POST arrives with no signature header at all
- THEN the endpoint returns HTTP 401 with no state change
- @e2e exclude backend HMAC verification: covered by PHPUnit

#### Scenario: No active source configured fails closed

The trust no longer lives on a source: the "source" of this scenario is now the `open-formulieren` consumer. It still fails closed, with 503 instead of 401, so the sender delivers again.

- GIVEN no `open-formulieren` consumer exists, or two exist
- WHEN a submission POST arrives
- THEN the endpoint returns HTTP 503 with error `openformulieren_connection_not_configured`
- AND nothing is written
- AND the administrators get one notification
- @e2e exclude backend webhook refusal: covered by PHPUnit and the live proof

### Requirement: Per-form mapping onto `ns#Case` contract fields (REQ-002)

Integriq MUST persist per-form mapping configuration as
`openformulieren_form_mapping` OR records (keyed by `formSlug`) and provide
a single testable `FormFieldMapper` class resolving a submission's raw
`values` onto the mandatory `ns#Case` contract fields `title`/`summary`/
`channel` and the optional `priority`, via three expression kinds (`from`,
`const`, `template`). A mapping config missing a mandatory contract field key
MUST be rejected before use. A declared `from`/`template` entry whose
referenced key is absent from the submitted values at runtime MUST raise a
typed `MappingResolutionException` — it MUST NOT return the literal
path/template string as if it were resolved data (the known
`oc-mapping-literal-leak` bug class this deliberately avoids).

#### Scenario: Full mapping resolves every declared field

- GIVEN a form mapping declaring `title`, `summary`, `channel`, and
  `priority`, each resolvable against the submitted values
- WHEN `FormFieldMapper` runs
- THEN all four normalised fields are populated with no error
- @e2e exclude backend mapping logic — covered by PHPUnit

#### Scenario: Partial mapping omits an undeclared optional field

- GIVEN a form mapping declaring only the three mandatory fields (no
  `priority` key)
- WHEN `FormFieldMapper` runs
- THEN `mappedPriority` is omitted (null) with no error
- @e2e exclude backend mapping logic — covered by PHPUnit

#### Scenario: Mapping config missing a mandatory field is rejected

- GIVEN a form mapping whose `fieldMapping` has no `channel` key
- WHEN the mapping config is validated
- THEN it is rejected before any submission is processed against it
- @e2e exclude backend mapping config validation — covered by PHPUnit

#### Scenario: Unresolvable declared field errors, never leaks the literal

- GIVEN a form mapping declaring `summary` as
  `{"type": "from", "value": "toelichting"}`
- WHEN a submission arrives whose `values` has no `toelichting` key
- THEN `FormFieldMapper` throws `MappingResolutionException` naming the
  field and the missing key — it never returns the literal string
  `"toelichting"` as the resolved summary
- @e2e exclude backend mapping logic — covered by PHPUnit

#### Scenario: Unresolvable template placeholder errors, never leaks the template

- GIVEN a form mapping declaring `title` as
  `{"type": "template", "value": "Aanvraag: {{aanvraagType}}"}`
- WHEN a submission arrives whose `values` has no `aanvraagType` key
- THEN `FormFieldMapper` throws `MappingResolutionException` — it never
  returns the unexpanded `"Aanvraag: {{aanvraagType}}"` string as the
  resolved title
- @e2e exclude backend mapping logic — covered by PHPUnit

### Requirement: Best-effort attachment handling (REQ-005)

Integriq MUST best-effort fetch each attachment ref present in a
submission payload and store it via OpenRegister's `FileService::addFile()`
onto the submission object, recording per-attachment outcome
(`fetched`/`failed`) independently of the submission's mapping outcome (an
attachment fetch failure MUST NOT fail the submission's `mapped` status).
Because the `ns#Case` contract has no attachment-carrying field, attachments
cannot flow through the handoff mapping itself; on a successful handoff,
Integriq MUST best-effort copy each successfully stored file onto the
created Case object via `FileService::copyFile()`, isolated per file (a copy
failure MUST NOT fail the already-completed handoff).

#### Scenario: Attachment fetch failure does not fail the submission

- GIVEN a submission whose payload includes an attachment ref pointing at an
  unreachable URL
- WHEN the webhook is processed
- THEN the submission still reaches `status=mapped`, with that attachment
  entry recorded `status=failed` and the mapped fields otherwise populated
- @e2e exclude backend attachment handling — covered by PHPUnit

#### Scenario: Successfully stored attachments are copied onto the Case after handoff

- GIVEN a `mapped` submission with one successfully stored attachment
- WHEN the handoff succeeds
- THEN the attachment is copied onto the created Case object; a copy
  failure is recorded but does not revert the already-completed handoff
- @e2e exclude backend attachment handling — covered by PHPUnit

@e2e A signed Open Formulieren submission for a mapped form is received,
normalised, and persisted as `mapped`; an authenticated user then triggers
the handoff and the submission becomes `handed_off` with a linked Case —
end-to-end UI coverage belongs to a future inbox/review surface (out of
scope here, see proposal.md), so this flow is exercised by PHPUnit end to
end instead (`OpenFormulierenControllerTest` + `OpenFormulierenIntakeServiceTest`).

### Requirement: The intake acts as the Open Formulieren connection's account (REQ-006)

Every OpenRegister write of the intake MUST run as the `userId` of the `open-formulieren` consumer, inside OpenRegister's `ObjectService::runAs()`, with the previous user restored afterwards. Before the first write the intake MUST check that the account exists, is enabled, and holds `create` on the destination schema of every enabled form mapping. When any check fails, or cannot run, the endpoint MUST answer 503 with a named error, write nothing, log an error and notify the administrators at most once per reason per hour. A repeated delivery of the same `submission.uuid` MUST NOT create a second case: the submission id is the idempotency key of OpenRegister's form submit. The intake MUST NOT use `runAsSystem()` or `_rbac: false` on a write.

#### Scenario: The case is created as the configured account

- GIVEN an `open-formulieren` consumer with `userId` `of-intake`, an account with `create` on the destination schema of the enabled mapping
- WHEN a correctly signed submission arrives without a login
- THEN the case is created with owner `of-intake`
- @e2e exclude backend identity: covered by PHPUnit through the real path and by the live proof

#### Scenario: A missing account fails loud

- GIVEN an `open-formulieren` consumer whose `userId` is empty, unknown or disabled
- WHEN a correctly signed submission arrives
- THEN the endpoint answers 503 with error `openformulieren_account_unavailable`
- AND nothing is written
- AND the administrators are told the Open Formulieren connection has no usable account
- @e2e exclude backend identity: covered by PHPUnit and the live proof

#### Scenario: An account without rights writes nothing

- GIVEN an account without `create` on an enabled mapping's destination schema, or rights that cannot be checked
- WHEN a correctly signed submission arrives
- THEN the endpoint answers 503 with error `openformulieren_account_lacks_rights`
- AND nothing is written
- @e2e exclude backend identity: covered by PHPUnit and the live proof

#### Scenario: A submission that was not stored is answered with 503

- GIVEN a usable account
- WHEN OpenRegister refuses the case write with a 5xx or fails unexpectedly
- THEN the endpoint answers 503 with error `submission_not_stored`
- AND the administrators get one notification
- @e2e exclude backend refusal path: covered by PHPUnit

#### Scenario: Existing configuration migrates without an account

- GIVEN no `open-formulieren` consumer and an enabled `open-formulieren` source with `configuration.webhookSignature.secret`
- WHEN the repair step runs
- THEN one `open-formulieren` consumer exists with that trust and an empty `userId`
- AND the administrators get one notification to choose the account
- AND a second run creates nothing
- @e2e exclude repair step: covered by PHPUnit and the live proof

### Requirement: The Open Formulieren connection's account is chosen and checked by an administrator (REQ-007)

The integriq admin settings MUST hold an Open Formulieren connection section that edits the one `open-formulieren` consumer: scheme, secret, header, tolerance and account. The secret MUST never be returned; a blank secret keeps the stored one. On save the account MUST be refused with a field error when it does not exist, is disabled, or lacks `create` on the destination schema of an enabled form mapping. An administrator account MUST save with a warning. The section MUST show in one line which account the intake acts as, or that none is set.

#### Scenario: Choosing a valid account

- GIVEN an administrator in the Open Formulieren connection section
- WHEN they choose an account that holds the rights and save
- THEN the consumer stores that account
- AND the section reads "Intake acts as" that account

#### Scenario: An account without rights is refused

- GIVEN an administrator in the Open Formulieren connection section
- WHEN they choose an account that does not exist, is disabled or cannot create in an enabled mapping's destination schema
- THEN the save is refused with a field error naming the account
- AND the stored account is unchanged

#### Scenario: No account set is shown plainly

- GIVEN an `open-formulieren` consumer without an account
- WHEN an administrator opens the section
- THEN it reads "No account set: Open Formulieren submissions are refused with 503"

### Requirement: An Open Formulieren mapping MUST be valid against its case schema before it is active (REQ-009)

Saving an `openformulieren_form_mapping` SHALL run OpenRegister's form destination validator against the target schema. A mapping with findings SHALL NOT be activated.

#### Scenario: A mapping without the case type is not activated
- **GIVEN** a mapping into dossiq `case` with no source and no fixed value for `caseType`
- **WHEN** an administrator activates it
- **THEN** activation is refused with `required-unmapped` on `caseType`

### Requirement: An Open Formulieren submit MUST create its case in the inbound request (REQ-010)

`inbound()` SHALL map the payload and create the case through OpenRegister's submit service in the same request, with the Open Formulieren submission id as idempotency key and `externalReference`. It SHALL answer 201 with the case reference, or 422 with findings. It SHALL store no submission for later processing.

#### Scenario: A valid submit returns the case reference
- **GIVEN** an active mapping and a valid Open Formulieren payload
- **WHEN** it arrives
- **THEN** the response is 201 with the dossiq case reference, and no `openformulieren_submission` object exists

#### Scenario: A redelivered submit creates one case
- **GIVEN** Open Formulieren retries a submit with the same submission id
- **WHEN** it arrives again
- **THEN** the first case's reference is returned and no second case exists

### Requirement: The Open Formulieren account MUST hold create on each active mapping's destination schema (REQ-011)

Before the first write, the intake SHALL check that the account of the `open-formulieren` consumer holds `create` on the destination schema of every enabled `openformulieren_form_mapping` (a mapping without a destination schema writes dossiq `case`). The enabled mappings SHALL be read as configuration, before any user is known. With no enabled mapping there is no right to check. The connection settings SHALL refuse an account that lacks one of those rights, naming each missing right with its schema (decision of 7 December 2026, option (a): an administrator sees a missing right before the first form fails).

#### Scenario: An account without create on a destination writes nothing
- **GIVEN** an enabled mapping into `case` and a connection account that may read and update `case` but not create
- **WHEN** a correctly signed submission arrives
- **THEN** the endpoint answers 503 with error `openformulieren_account_lacks_rights`
- **AND** no case is created

#### Scenario: The settings name each missing right
- **GIVEN** enabled mappings into `case` and `permit`, and a disabled mapping into `archive`
- **WHEN** an administrator chooses an account that creates in none of them
- **THEN** the save is refused with "lacks create on case, create on permit"
