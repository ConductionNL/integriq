# Tasks: open-formulieren-attachments-onto-the-case

- [x] 1.1 `DestinationSubmitter::submit()` takes the submission's `attachments`; after a created object `AttachmentHandover` queues `FetchOpenFormulierenAttachmentsJob` with the object, the account and the refs. The controller passes the payload's `attachments`.
  - Files: lib/Service/OpenFormulieren/DestinationSubmitter.php, lib/Service/OpenFormulieren/DestinationSubmitterInterface.php, lib/Service/OpenFormulieren/AttachmentHandover.php, lib/Controller/OpenFormulierenController.php
  - Test: `DestinationSubmitterTest::testTheAttachmentsAreQueuedForTheCreatedObject`, `::testNothingIsQueuedWithoutACaseOrWithoutAttachments`; `AttachmentHandoverTest` (target, account, refs; nothing without them; a queue failure never fails the submit); `OpenFormulierenAnswersTest::testTheInboundPayloadIsReadAndTheCaseAnswered` (the payload's attachments reach the submitter).
- [x] 1.2 `FetchOpenFormulierenAttachmentsJob` runs as the queued account through `OpenFormulierenConnection::runAs()`; without a usable account it writes nothing.
  - Files: lib/Service/OpenFormulieren/FetchOpenFormulierenAttachmentsJob.php
  - Test: `FetchOpenFormulierenAttachmentsJobTest`.
- [x] 1.3 `SubmissionAttachmentFetcher` downloads each https ref and stores it on the created object through `FileService::addFile()`, tagged `open-formulieren-bijlage`; per-attachment outcome, a failure isolated, a file the object has skipped, at most 50 attachments of 100 MB.
  - Files: lib/Service/OpenFormulieren/SubmissionAttachmentFetcher.php
  - Test: `SubmissionAttachmentFetcherTest`.
- [ ] 1.4 Live: a signed Open Formulieren submission with one reachable and one unreachable attachment on a dev instance creates the case, answers 201, and after `cron` the case has the reachable file and the log names the other as failed.
- [ ] 2.1 `composer check:strict`, `npm run lint`, `openspec validate open-formulieren-attachments-onto-the-case --strict`
