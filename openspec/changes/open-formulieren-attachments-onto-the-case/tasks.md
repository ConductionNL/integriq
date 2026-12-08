# Tasks: open-formulieren-attachments-onto-the-case

- [x] 1.1 The controller submits through `AttachingSubmitter`, in front of `DestinationSubmitter` (unchanged): it reads the webhook body, creates the case, then `AttachmentHandover` queues `FetchOpenFormulierenAttachmentsJob` with the created object (the answer's first write), the account the submit ran as and the body's `attachments`. A refusal queues nothing; a queue failure is logged and never fails the submit.
  - Files: lib/Service/OpenFormulieren/AttachingSubmitter.php, lib/Service/OpenFormulieren/AttachmentHandover.php, lib/Controller/OpenFormulierenController.php
  - Test: `AttachingSubmitterTest`, `AttachmentHandoverTest`; the controller tests (`OpenFormulierenControllerTest`, `OpenFormulierenAnswersTest`, `OpenFormulierenConnectionIntakeTest`) run through it unchanged.
- [x] 1.2 `FetchOpenFormulierenAttachmentsJob` runs as the queued account through `OpenFormulierenConnection::runAs()`; without a usable account it writes nothing.
  - Files: lib/Service/OpenFormulieren/FetchOpenFormulierenAttachmentsJob.php
  - Test: `FetchOpenFormulierenAttachmentsJobTest`.
- [x] 1.3 `SubmissionAttachmentFetcher` downloads each https ref and stores it on the created object through `FileService::addFile()`, tagged `open-formulieren-bijlage`; per-attachment outcome, a failure isolated, a file the object has skipped, at most 50 attachments of 100 MB.
  - Files: lib/Service/OpenFormulieren/SubmissionAttachmentFetcher.php
  - Test: `SubmissionAttachmentFetcherTest`.
- [ ] 1.4 Live: a signed Open Formulieren submission with one reachable and one unreachable attachment on a dev instance creates the case, answers 201, and after `cron` the case has the reachable file and the log names the other as failed.
- [ ] 2.1 `composer check:strict`, `npm run lint`, `openspec validate open-formulieren-attachments-onto-the-case --strict`
  - 8 Dec 2026 (b-integriq, cloud): hydra diff-check GREEN (gates incl. gate-122 and gate-123, units, floor, phpcs, phpstan, phpmd, phpunit; no new findings). `check:strict`: phpcs, phpmd and PHPUnit fail only on code this change does not touch (PHPUnit 12845 tests, the one failure `StaffToUntisSetTest`, inherited); psalm not run (needs PHP >= 8.3.16, the sandbox has 8.3.6 and the PHP 8.4 install was refused by the session's permission check). `npm run lint` exit 0 (warnings only). `openspec validate` not run (the CLI download was refused by the permission check). Left open for those two.
