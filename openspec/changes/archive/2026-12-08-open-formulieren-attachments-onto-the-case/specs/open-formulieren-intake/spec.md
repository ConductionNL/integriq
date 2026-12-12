## REMOVED Requirements

### Requirement: Best-effort attachment handling (REQ-005)

**Reason**: Its staging path is gone. Since `open-formulieren-submits-into-its-case` the submit creates the case in the inbound request, so there is no submission object to store attachments on and no handoff after which to copy them onto the case. REQ-005 is restated below as "Attachments are stored on the case the submission created (REQ-005)": the files go straight onto the created case from a background job, scanned for malware first.
**Migration**: None; nothing was stored on staging objects after 8 December 2026, and the staging schema is removed.

## ADDED Requirements

### Requirement: Attachments are stored on the case the submission created (REQ-005)

Integriq MUST store each attachment ref of an Open Formulieren submission as a file on the object the submit created, tagged `open-formulieren-bijlage`, from a background job acting as the connection's account (`runAs()`), never as no user. The submit's answer SHALL NOT wait for or depend on the attachments. Each attachment SHALL pass OpenRegister's upload malware check before it is written. Each outcome (`stored`, `skipped`, `failed`) SHALL be logged, and one failure SHALL NOT stop the others.

#### Scenario: The attachments are stored on the created case after the answer

- **GIVEN** an enabled mapping and a signed submission with one attachment ref
- **WHEN** it arrives
- **THEN** the response is 201 with the case reference
- **AND** a job is queued with the created object, the connection's account and the ref
- **AND** when the job runs, the case object has the file, tagged `open-formulieren-bijlage`
- @e2e exclude backend attachment handling — covered by PHPUnit

#### Scenario: An attachment that cannot be fetched does not fail the submission

- **GIVEN** an enabled mapping and a signed submission whose only attachment ref points at an unreachable URL
- **WHEN** it arrives and the job runs
- **THEN** the response is 201 with the case reference and the case stays as created
- **AND** the attachment is logged `failed`
- @e2e exclude backend attachment handling — covered by PHPUnit

#### Scenario: An attachment that cannot be fetched does not stop the others

- **GIVEN** a submission with three attachment refs, the second pointing at an unreachable URL
- **WHEN** the job runs
- **THEN** the first and third are stored on the case and the second is logged `failed`
- @e2e exclude backend attachment handling — covered by PHPUnit

#### Scenario: A redelivered submission adds no second copy

- **GIVEN** a case that already has `foto.jpg` from the first delivery
- **WHEN** Open Formulieren delivers the same submission again and the job runs
- **THEN** `foto.jpg` is skipped and not downloaded again
- @e2e exclude backend attachment handling — covered by PHPUnit

#### Scenario: Only https attachment URLs are fetched

- **GIVEN** attachment refs with an `http`, a `file` and an `https` URL carrying a user and password
- **WHEN** the job runs
- **THEN** none is downloaded and each is logged `failed`
- @e2e exclude backend attachment handling — covered by PHPUnit

#### Scenario: An attachment is scanned before it is stored

- **GIVEN** a submission with two attachment refs, the second carrying a file the malware scanner finds infected
- **WHEN** the job runs
- **THEN** the first is stored on the case with its clean verdict recorded and the second is logged `failed` and not written
- **AND** when OpenRegister offers no malware check, or `files_antivirus` has no working scanner, no attachment is written and each is logged `failed`
- @e2e exclude backend attachment handling — covered by PHPUnit

#### Scenario: Attachments beyond the limits are not stored

- **GIVEN** a submission with 51 attachment refs, or one attachment larger than 100 MB
- **WHEN** the job runs
- **THEN** the first 50 are stored and the 51st is logged `skipped`, and the oversized attachment is logged `failed` and not written
- **AND** the files live in the created object's own folder, since the `ns#Case` contract has no attachment field
- @e2e exclude backend attachment handling — covered by PHPUnit
