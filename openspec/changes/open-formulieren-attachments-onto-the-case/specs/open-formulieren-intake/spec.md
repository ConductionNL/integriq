## MODIFIED Requirements

### Requirement: Best-effort attachment handling (REQ-005)

Integriq MUST best-effort store each attachment ref of an Open Formulieren submission as a file on the object the submit created, through OpenRegister's `FileService::addFile()`, tagged `open-formulieren-bijlage`. Each downloaded attachment SHALL pass OpenRegister's upload malware check (`UploadMalwareCheckInterface::scanBytes()`) before it is written, and its verdict SHALL be recorded on the stored file; an attachment that is not clean, or that cannot be scanned because no scanner is available, SHALL NOT be written and SHALL be logged `failed`. The attachments SHALL be fetched outside the inbound request, by a background job that acts as the account the submit ran as (the Open Formulieren connection's account, through its `runAs()`), never as no user. The submit's answer SHALL NOT wait for, or depend on, the attachments: a refused submit queues none, and a failure to queue or to fetch never changes the answer or the created object. Each attachment's outcome (`stored`, `skipped` or `failed`) SHALL be logged, and one failure SHALL NOT stop the others. Only `https` URLs without credentials in the URL SHALL be fetched, through Nextcloud's HTTP client (which refuses local and private addresses), at most 50 attachments of at most 100 MB each. A file name the object already has SHALL be skipped, so a redelivered submission adds no second copy. The `ns#Case` contract has no attachment field, so the files live in the object's own folder.

#### Scenario: The attachments are stored on the created case after the answer

- **GIVEN** an enabled mapping and a signed submission with one attachment ref
- **WHEN** it arrives
- **THEN** the response is 201 with the case reference
- **AND** a job is queued with the created object, the connection's account and the ref
- **AND** when the job runs, the case object has the file, tagged `open-formulieren-bijlage`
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
