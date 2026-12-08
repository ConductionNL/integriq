## ADDED Requirements

### Requirement: An Open Formulieren mapping MUST be valid against its case schema before it is active

Saving an `openformulieren_form_mapping` SHALL run OpenRegister's form destination validator against the target schema. A mapping with findings SHALL NOT be activated.

#### Scenario: A mapping without the case type is not activated
- **GIVEN** a mapping into dossiq `case` with no source and no fixed value for `caseType`
- **WHEN** an administrator activates it
- **THEN** activation is refused with `required-unmapped` on `caseType`

### Requirement: An Open Formulieren submit MUST create its case in the inbound request

`inbound()` SHALL map the payload and create the case through OpenRegister's submit service in the same request, with the Open Formulieren submission id as idempotency key and `externalReference`. It SHALL answer 201 with the case reference, or 422 with findings. It SHALL store no submission for later processing.

#### Scenario: A valid submit returns the case reference
- **GIVEN** an active mapping and a valid Open Formulieren payload
- **WHEN** it arrives
- **THEN** the response is 201 with the dossiq case reference, and no `openformulieren_submission` object exists

#### Scenario: A redelivered submit creates one case
- **GIVEN** Open Formulieren retries a submit with the same submission id
- **WHEN** it arrives again
- **THEN** the first case's reference is returned and no second case exists

### Requirement: The Open Formulieren account MUST hold create on each active mapping's destination schema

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

## MODIFIED Requirements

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

## REMOVED Requirements

### Requirement: `openformulieren_submission` lifecycle with per-submission isolation (REQ-003)

**Reason**: The submit creates its case in the inbound request; nothing is staged. The drain reported zero pending on the demo host on 7 December 2026, so the staging schema, its service and `occ integriq:openformulieren:drain` are gone.
**Migration**: None at zero pending. Dropping the schema's existing table on a deployment is a runbook step.

### Requirement: Declared `ns#Case` handoff, executed by a real authenticated actor (REQ-004)

**Reason**: Nothing is staged to hand off. `GET /api/open-formulieren/submissions/{id}`, `POST /api/open-formulieren/submissions/{id}/handoff` and the actions `open-formulieren.status` and `open-formulieren.handoff` are removed.
**Migration**: None; the case reference is in the 201 answer of the inbound submit.

### Requirement: Submissions are open to the intake account, the handlers and administrators only (REQ-008)

**Reason**: The schema whose authorization block this governed is retired. The groups `openformulieren-intake` and `openformulieren-behandelaars` stay: the connection account still joins the intake group, and a destination schema may grant them.
**Migration**: None.
